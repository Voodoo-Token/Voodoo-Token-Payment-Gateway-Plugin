<?php
/**
 * Plugin Name: Voodoo Token Payment Gateway (PulseChain)
 * Plugin URI: https://voodootoken.com
 * Description: Accept Voodoo Token (VDO) payments on PulseChain in WooCommerce. Configurable merchant wallet, LiveCoinWatch pricing, automatic on-chain verification.
 * Version: 1.4.4
 * Requires Plugins: woocommerce
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.8
 * WC tested up to: 9.6
 * Author: Voodoo Token
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: voodoo-token-payment-gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

define('VOODOO_VDO_PG_VERSION', '1.4.4');
define('VOODOO_VDO_PG_PATH', plugin_dir_path(__FILE__));
define('VOODOO_VDO_PG_URL', plugin_dir_url(__FILE__));

/**
 * Unique build stamp — change the BUILD file before each zip upload.
 *
 * @return string
 */
function voodoo_vdo_pg_read_build_id() {
    $build_file = VOODOO_VDO_PG_PATH . 'BUILD';
    if (is_readable($build_file)) {
        $build = trim((string) file_get_contents($build_file));
        if ('' !== $build) {
            return preg_replace('/[^0-9A-Za-z._-]/', '', $build);
        }
    }

    return '202607072130';
}

define('VOODOO_VDO_PG_BUILD', voodoo_vdo_pg_read_build_id());
define('VOODOO_VDO_PG_RELEASE', VOODOO_VDO_PG_VERSION . '.' . VOODOO_VDO_PG_BUILD);

/**
 * Cache-busting version for JS/CSS (release id + file modification time).
 *
 * @param string $relative_path Path relative to plugin root.
 * @return string
 */
function voodoo_vdo_pg_asset_version($relative_path = '') {
    $version = VOODOO_VDO_PG_RELEASE;
    $relative_path = ltrim((string) $relative_path, '/');

    if ('' !== $relative_path) {
        $absolute = VOODOO_VDO_PG_PATH . $relative_path;
        if (is_readable($absolute)) {
            return $version . '.' . filemtime($absolute);
        }
    }

    return $version;
}

/**
 * Clear plugin caches after upload/upgrade so new PHP/JS is used immediately.
 */
function voodoo_vdo_pg_flush_upgrade_caches() {
    global $wpdb;

    if (isset($wpdb) && $wpdb instanceof wpdb) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_voodoo_vdo_%' OR option_name LIKE '_transient_timeout_voodoo_vdo_%'"
        );
    }

    wp_cache_delete('voodoo_vdo_pg_version', 'options');
    wp_cache_delete('voodoo_vdo_pg_build', 'options');

    if (function_exists('wp_cache_flush')) {
        wp_cache_flush();
    }

    if (function_exists('opcache_reset') && apply_filters('voodoo_vdo_pg_reset_opcache_on_upgrade', true)) {
        @opcache_reset();
    }
}

/**
 * Persist release metadata and run post-upgrade tasks.
 *
 * @param bool $show_admin_notice
 */
function voodoo_vdo_pg_apply_upgrade($show_admin_notice = false) {
    update_option('voodoo_vdo_pg_version', VOODOO_VDO_PG_VERSION);
    update_option('voodoo_vdo_pg_build', VOODOO_VDO_PG_BUILD);

    voodoo_vdo_pg_flush_upgrade_caches();

    if (!wp_next_scheduled('voodoo_vdo_check_pending_payments')) {
        wp_schedule_event(time(), 'two_minutes', 'voodoo_vdo_check_pending_payments');
    }

    if (class_exists('Voodoo_Chain')) {
        Voodoo_Chain::check_pending_orders();
    }

    if ($show_admin_notice && function_exists('get_current_user_id')) {
        $user_id = get_current_user_id();
        if ($user_id) {
            set_transient(
                'voodoo_vdo_pg_upgrade_notice_' . $user_id,
                VOODOO_VDO_PG_RELEASE,
                MINUTE_IN_SECONDS
            );
        }
    }
}
define('VOODOO_VDO_PG_TOKEN', '0x1c5f8e8E84AcC71650F7a627cfA5B24B80f44f00');
define('VOODOO_VDO_PG_DECIMALS', 18);
define('VOODOO_VDO_PG_CHAIN_ID', 369);
define('VOODOO_VDO_PG_RPC', 'https://rpc.pulsechain.com');
define('VOODOO_VDO_PG_SCAN_API', 'https://api.scan.pulsechain.com/api');
define('VOODOO_VDO_PG_TRANSFER_TOPIC', '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef');
define('VOODOO_VDO_PG_LCW_DEFAULT_KEY', '');
define('VOODOO_VDO_PG_LCW_DEFAULT_CODE', 'VDO');
define('VOODOO_VDO_PG_LCW_DEFAULT_ICON', 'https://lcw.nyc3.cdn.digitaloceanspaces.com/production/currencies/64/vdo.png');

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

function voodoo_vdo_pg_cron_schedules($schedules) {
    $schedules['two_minutes'] = array(
        'interval' => 120,
        'display'  => __('Every 2 Minutes', 'voodoo-token-payment-gateway'),
    );
    return $schedules;
}
add_filter('cron_schedules', 'voodoo_vdo_pg_cron_schedules');

register_activation_hook(__FILE__, 'voodoo_vdo_pg_activate');
register_deactivation_hook(__FILE__, 'voodoo_vdo_pg_deactivate');
register_uninstall_hook(__FILE__, 'voodoo_vdo_pg_uninstall');

function voodoo_vdo_pg_activate() {
    if (!class_exists('WooCommerce')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            esc_html__('Voodoo Token Payment Gateway requires WooCommerce to be installed and active.', 'voodoo-token-payment-gateway'),
            esc_html__('Plugin Activation Error', 'voodoo-token-payment-gateway'),
            array('back_link' => true)
        );
    }

    voodoo_vdo_pg_apply_upgrade(true);
}

function voodoo_vdo_pg_deactivate() {
    wp_clear_scheduled_hook('voodoo_vdo_check_pending_payments');
}

function voodoo_vdo_pg_uninstall() {
    wp_clear_scheduled_hook('voodoo_vdo_check_pending_payments');
}

add_action('plugins_loaded', 'voodoo_vdo_pg_bootstrap', 20);

function voodoo_vdo_pg_bootstrap() {
    if (!class_exists('WooCommerce') || !class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', 'voodoo_vdo_pg_missing_wc_notice');
        return;
    }

    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-logger.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-safety.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-price.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-chain.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-payment-gateway.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-order-messaging.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-admin-diagnostics.php';
    require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-cache-bypass.php';
    Voodoo_Safety::init();
    Voodoo_Order_Messaging::init();
    Voodoo_Cache_Bypass::init();
    if (is_admin()) {
        Voodoo_Admin_Diagnostics::init();
    }

    if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        require_once VOODOO_VDO_PG_PATH . 'includes/class-voodoo-blocks-integration.php';
    }

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'Voodoo_VDO_Payment_Gateway';
        return $gateways;
    });

    if (class_exists('Voodoo_VDO_Blocks_Integration')) {
        add_action('woocommerce_blocks_payment_method_type_registration', 'voodoo_vdo_pg_register_blocks_payment_method');
    }

    add_action('woocommerce_checkout_order_processed', 'voodoo_vdo_pg_record_order_session', 20);
    add_action('woocommerce_store_api_checkout_order_processed', 'voodoo_vdo_pg_record_order_session', 20);
    add_action('woocommerce_payment_complete', 'voodoo_vdo_pg_empty_cart_on_payment', 20);
    add_filter('woocommerce_payment_complete_order_status', 'voodoo_vdo_pg_payment_complete_order_status', 10, 3);
    add_filter('woocommerce_valid_order_statuses_for_payment_complete', 'voodoo_vdo_pg_valid_payment_complete_statuses', 10, 2);
    add_filter('woocommerce_valid_order_statuses_for_payment', 'voodoo_vdo_pg_valid_order_statuses_for_payment', 10, 2);
    add_action('voodoo_vdo_check_pending_payments', 'voodoo_vdo_pg_check_pending_payments');
    add_action('rest_api_init', 'voodoo_vdo_pg_register_rest_routes');
    add_filter('rest_post_dispatch', 'voodoo_vdo_pg_rest_nocache_headers', 10, 3);
    add_action('send_headers', 'voodoo_vdo_pg_send_payment_page_nocache_headers');
    add_action('wp_head', 'voodoo_vdo_pg_payment_page_cache_meta', 1);
    add_action('wp_enqueue_scripts', 'voodoo_vdo_pg_enqueue_frontend_assets');
    add_action('wp_enqueue_scripts', 'voodoo_vdo_pg_enqueue_payment_page_assets', 100);
    add_action('template_redirect', 'voodoo_vdo_pg_prevent_payment_page_cache', 5);
    add_action('template_redirect', 'voodoo_vdo_pg_enqueue_payment_page_assets', 20);
    add_action('wp_footer', 'voodoo_vdo_pg_payment_monitor_footer_fallback', 999);
    add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'voodoo_vdo_pg_action_links');
    add_action('plugins_loaded', 'voodoo_vdo_pg_maybe_upgrade', 25);
    add_action('admin_notices', 'voodoo_vdo_pg_show_upgrade_notice');
    add_filter('plugin_row_meta', 'voodoo_vdo_pg_plugin_row_meta', 10, 2);
    add_filter('woocommerce_order_actions', 'voodoo_vdo_pg_order_actions', 10, 2);
    add_action('woocommerce_order_action_voodoo_vdo_recheck_payment', 'voodoo_vdo_pg_admin_recheck_payment');
    add_action('woocommerce_admin_order_data_after_billing_address', 'voodoo_vdo_pg_render_admin_order_payment_details');
    add_action('woocommerce_order_details_after_order_table', 'voodoo_vdo_pg_render_customer_order_payment_details', 15);
}

function voodoo_vdo_pg_show_upgrade_notice() {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    $user_id = get_current_user_id();
    $release = get_transient('voodoo_vdo_pg_upgrade_notice_' . $user_id);
    if (!$release) {
        return;
    }

    delete_transient('voodoo_vdo_pg_upgrade_notice_' . $user_id);

    echo '<div class="notice notice-success is-dismissible"><p>';
    echo esc_html( __('Voodoo VDO plugin updated. Caches were cleared.', 'voodoo-token-payment-gateway') );
    echo '</p></div>';
}

function voodoo_vdo_pg_plugin_row_meta($links, $file) {
    if (plugin_basename(__FILE__) !== $file) {
        return $links;
    }

    // Version display removed per user request - no longer shown in plugin list
    return $links;
}

function voodoo_vdo_pg_order_actions($actions, $order) {
    if (
        $order instanceof WC_Order &&
        voodoo_vdo_pg_is_plugin_order($order) &&
        $order->has_status(array('on-hold', 'pending'))
    ) {
        $actions['voodoo_vdo_recheck_payment'] = __('Recheck VDO payment on-chain', 'voodoo-token-payment-gateway');
    }

    return $actions;
}

function voodoo_vdo_pg_admin_recheck_payment($order) {
    if (!$order instanceof WC_Order || !class_exists('Voodoo_Chain')) {
        return;
    }

    $completed = voodoo_vdo_pg_with_order_write_context(function () use ($order) {
        if (Voodoo_Chain::verify_single_order($order)) {
            return true;
        }

        return Voodoo_Chain::force_complete_verified_order($order);
    });

    if ($completed) {
        $order->add_order_note(__('[VDO] Admin recheck confirmed payment on-chain.', 'voodoo-token-payment-gateway'));
        return;
    }

    $order->add_order_note(__('[VDO] Admin recheck: no matching payment found yet.', 'voodoo-token-payment-gateway'));
}

function voodoo_vdo_pg_maybe_upgrade() {
    $installed_version = get_option('voodoo_vdo_pg_version', '0');
    $installed_build   = (string) get_option('voodoo_vdo_pg_build', '');

    if (
        version_compare($installed_version, VOODOO_VDO_PG_VERSION, '>=') &&
        $installed_build === VOODOO_VDO_PG_BUILD
    ) {
        return;
    }

    voodoo_vdo_pg_apply_upgrade(true);
}

function voodoo_vdo_pg_mark_inline_monitor_rendered($order_id) {
    if (!isset($GLOBALS['voodoo_vdo_pg_inline_monitor_orders'])) {
        $GLOBALS['voodoo_vdo_pg_inline_monitor_orders'] = array();
    }
    $GLOBALS['voodoo_vdo_pg_inline_monitor_orders'][absint($order_id)] = true;
}

function voodoo_vdo_pg_inline_monitor_rendered($order_id) {
    return !empty($GLOBALS['voodoo_vdo_pg_inline_monitor_orders'][absint($order_id)]);
}

function voodoo_vdo_pg_action_links($links) {
    if (!class_exists('WooCommerce')) {
        return $links;
    }
    $settings = sprintf(
        '<a href="%s">%s</a>',
        esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=voodoo-vdo')),
        esc_html__('Settings', 'voodoo-token-payment-gateway')
    );
    array_unshift($links, $settings);
    return $links;
}

function voodoo_vdo_pg_missing_wc_notice() {
    if (!current_user_can('activate_plugins')) {
        return;
    }
    echo '<div class="notice notice-error"><p>';
    echo esc_html__('Voodoo Token Payment Gateway requires WooCommerce to be installed and active.', 'voodoo-token-payment-gateway');
    echo '</p></div>';
}

function voodoo_vdo_pg_register_blocks_payment_method($registry) {
    if (!function_exists('WC') || !WC()->payment_gateways()) {
        return;
    }
    $gateway = WC()->payment_gateways()->payment_gateways()['voodoo-vdo'] ?? null;
    if ($gateway) {
        $registry->register(new Voodoo_VDO_Blocks_Integration($gateway));
    }
}

function voodoo_vdo_pg_is_plugin_order($order) {
    return $order instanceof WC_Order && $order->get_payment_method() === 'voodoo-vdo';
}

/**
 * Allow thank-you page access via stored status nonce or WooCommerce order key.
 */
function voodoo_vdo_pg_can_access_order($order, $nonce = '', $order_key = '') {
    if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order)) {
        return false;
    }

    $stored_nonce = (string) $order->get_meta('_voodoo_vdo_status_nonce', true);
    $nonce        = sanitize_text_field($nonce);

    if ('' !== $nonce && '' !== $stored_nonce && hash_equals($stored_nonce, $nonce)) {
        return true;
    }

    $order_key = sanitize_text_field($order_key);
    if ('' !== $order_key && hash_equals($order->get_order_key(), $order_key)) {
        return true;
    }

    return false;
}

function voodoo_vdo_pg_record_order_session($order) {
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }
    if (!voodoo_vdo_pg_is_plugin_order($order) || !function_exists('WC') || !WC()->session) {
        return;
    }
    $key = WC()->session->get_customer_id();
    if ($key) {
        $order->update_meta_data('_voodoo_vdo_session_key', $key);
        $order->save();
    }
}

/**
 * Always move paid VDO orders to Processing (never skip straight to Completed).
 */
function voodoo_vdo_pg_payment_complete_order_status($status, $order_id, $order) {
    if (!$order instanceof WC_Order) {
        $order = wc_get_order($order_id);
    }
    if (voodoo_vdo_pg_is_plugin_order($order)) {
        return 'processing';
    }
    return $status;
}

/**
 * Ensure on-hold VDO orders are eligible for payment completion hooks.
 */
function voodoo_vdo_pg_valid_payment_complete_statuses($statuses, $order) {
    if ($order instanceof WC_Order && voodoo_vdo_pg_is_plugin_order($order)) {
        foreach (array('on-hold', 'pending', 'failed', 'cancelled') as $status) {
            if (!in_array($status, $statuses, true)) {
                $statuses[] = $status;
            }
        }
    }
    return $statuses;
}

/**
 * Treat awaiting-crypto on-hold orders as needing payment (WC REST set_paid pattern).
 */
function voodoo_vdo_pg_valid_order_statuses_for_payment($statuses, $order) {
    if ($order instanceof WC_Order && voodoo_vdo_pg_is_plugin_order($order)) {
        if (!in_array('on-hold', $statuses, true)) {
            $statuses[] = 'on-hold';
        }
    }
    return $statuses;
}

function voodoo_vdo_pg_empty_cart_on_payment($order_id) {
    $order = wc_get_order($order_id);
    if (!voodoo_vdo_pg_is_plugin_order($order)) {
        return;
    }
    $user_id = $order->get_customer_id();
    if ($user_id) {
        delete_user_meta($user_id, '_woocommerce_persistent_cart_' . get_current_blog_id());
    }
    if (function_exists('WC') && WC()->cart) {
        WC()->cart->empty_cart();
    }
}

function voodoo_vdo_pg_check_pending_payments() {
    if (!class_exists('Voodoo_Chain')) {
        return;
    }

    voodoo_vdo_pg_with_order_write_context(function () {
        Voodoo_Chain::check_pending_orders();
    });
}

function voodoo_vdo_pg_rate_limit($action, $max = 40, $window = 60) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
    $key = 'voodoo_vdo_rl_' . md5($action . '|' . $ip);
    $count = (int) get_transient($key);

    if ($count >= $max) {
        return false;
    }

    set_transient($key, $count + 1, $window);
    return true;
}

function voodoo_vdo_pg_register_rest_routes() {
    register_rest_route('voodoo-vdo/v1', '/order-status/', array(
        'methods'             => array('GET', 'POST'),
        'callback'            => 'voodoo_vdo_pg_rest_order_status',
        'permission_callback' => '__return_true',
    ));

    register_rest_route('voodoo-vdo/v1', '/live-quote/', array(
        'methods'             => array('GET', 'POST'),
        'callback'            => 'voodoo_vdo_pg_rest_live_quote',
        'permission_callback' => '__return_true',
    ));

    register_rest_route('voodoo-vdo/v1', '/confirm-payment/', array(
        'methods'             => array('GET', 'POST'),
        'callback'            => 'voodoo_vdo_pg_rest_confirm_payment',
        'permission_callback' => '__return_true',
    ));

    register_rest_route('voodoo-vdo/v1', '/wallet-transfers/', array(
        'methods'             => array('GET', 'POST'),
        'callback'            => 'voodoo_vdo_pg_rest_wallet_transfers',
        'permission_callback' => '__return_true',
    ));
}

/**
 * Prevent CDN/host caches from storing live payment API responses.
 *
 * @param WP_HTTP_Response $response
 * @param WP_REST_Server   $server
 * @param WP_REST_Request  $request
 * @return WP_HTTP_Response
 */
function voodoo_vdo_pg_rest_nocache_headers($response, $server, $request) {
    if (!$request instanceof WP_REST_Request) {
        return $response;
    }

    $route = (string) $request->get_route();
    if (strpos($route, '/voodoo-vdo/v1/') === false) {
        return $response;
    }

    if (function_exists('rest_send_nocache_headers')) {
        rest_send_nocache_headers($response);
    }

    $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
    $response->header('Pragma', 'no-cache');
    $response->header('Expires', '0');
    $response->header('Vary', 'Cookie');

    return $response;
}

function voodoo_vdo_pg_rest_confirm_payment($request) {
    voodoo_vdo_pg_bootstrap_wc_for_rest();

    if (!voodoo_vdo_pg_rate_limit('confirm_payment', 30, 60)) {
        return new WP_Error('rate_limited', __('Too many requests. Please wait a moment.', 'voodoo-token-payment-gateway'), array('status' => 429));
    }

    $order_id     = absint($request->get_param('order_id'));
    $nonce        = sanitize_text_field($request->get_param('nonce'));
    $order_key    = sanitize_text_field($request->get_param('key'));
    $tx_hash      = sanitize_text_field($request->get_param('tx_hash'));
    $received_vdo = $request->get_param('received_vdo');

    if (!$order_id || !$tx_hash) {
        return new WP_Error('missing_params', __('Missing payment confirmation data.', 'voodoo-token-payment-gateway'), array('status' => 400));
    }

    if ('' === $received_vdo || null === $received_vdo) {
        $received_vdo = 0;
    }

    $order = wc_get_order($order_id);
    if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
        return new WP_Error('invalid_order', __('Invalid order.', 'voodoo-token-payment-gateway'), array('status' => 404));
    }

    if (!voodoo_vdo_pg_can_access_order($order, $nonce, $order_key)) {
        Voodoo_Logger::warning('Payment confirm denied: invalid order access', array('order_id' => $order_id));
        return new WP_Error('invalid_nonce', __('Invalid nonce.', 'voodoo-token-payment-gateway'), array('status' => 403));
    }

    if (!class_exists('Voodoo_Chain')) {
        return new WP_Error('chain_unavailable', __('Payment verifier unavailable.', 'voodoo-token-payment-gateway'), array('status' => 500));
    }

    $result = voodoo_vdo_pg_with_order_write_context(function () use ($order, $tx_hash, $received_vdo) {
        return Voodoo_Chain::confirm_payment_for_order($order, $tx_hash, $received_vdo);
    });
    if (is_wp_error($result)) {
        return $result;
    }

    return $result;
}

function voodoo_vdo_pg_rest_wallet_transfers($request) {
    voodoo_vdo_pg_bootstrap_wc_for_rest();

    if (!voodoo_vdo_pg_rate_limit('wallet_transfers', 40, 60)) {
        return new WP_Error('rate_limited', __('Too many requests. Please wait a moment.', 'voodoo-token-payment-gateway'), array('status' => 429));
    }

    $order_id  = absint($request->get_param('order_id'));
    $nonce     = sanitize_text_field($request->get_param('nonce'));
    $order_key = sanitize_text_field($request->get_param('key'));

    if (!$order_id) {
        return new WP_Error('missing_order_id', __('Order ID missing.', 'voodoo-token-payment-gateway'), array('status' => 400));
    }

    $order = wc_get_order($order_id);
    if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
        return new WP_Error('invalid_order', __('Invalid order.', 'voodoo-token-payment-gateway'), array('status' => 404));
    }

    if (!voodoo_vdo_pg_can_access_order($order, $nonce, $order_key)) {
        return new WP_Error('invalid_nonce', __('Invalid nonce.', 'voodoo-token-payment-gateway'), array('status' => 403));
    }

    $wallet = $order->get_meta('_voodoo_vdo_wallet', true);
    if (!$wallet) {
        return new WP_Error('missing_wallet', __('Payment wallet unavailable.', 'voodoo-token-payment-gateway'), array('status' => 500));
    }

    if (!class_exists('Voodoo_Chain')) {
        return new WP_Error('chain_unavailable', __('Payment verifier unavailable.', 'voodoo-token-payment-gateway'), array('status' => 500));
    }

    $transfers = Voodoo_Chain::fetch_wallet_transfers_for_api($wallet);
    if (false === $transfers) {
        return new WP_Error('scan_unavailable', __('Could not load wallet transfers.', 'voodoo-token-payment-gateway'), array('status' => 503));
    }

    return array(
        'wallet'    => $wallet,
        'token'     => VOODOO_VDO_PG_TOKEN,
        'transfers' => $transfers,
    );
}

function voodoo_vdo_pg_get_gateway_instance() {
    if (!function_exists('WC')) {
        return null;
    }

    $payment_gateways = WC()->payment_gateways();
    if (!$payment_gateways) {
        return null;
    }

    $gateways = $payment_gateways->payment_gateways();
    if (isset($gateways['voodoo-vdo'])) {
        return $gateways['voodoo-vdo'];
    }

    $payment_gateways->init();
    $gateways = $payment_gateways->payment_gateways();
    return $gateways['voodoo-vdo'] ?? null;
}

function voodoo_vdo_pg_ensure_wc_session() {
    if (!function_exists('WC')) {
        return;
    }

    if (is_null(WC()->session)) {
        WC()->initialize_session();
    }

    if (function_exists('wc_load_cart')) {
        wc_load_cart();
    }
}

function voodoo_vdo_pg_get_checkout_cart_total() {
    voodoo_vdo_pg_ensure_wc_session();

    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return 0.0;
    }

    WC()->cart->calculate_totals();
    return Voodoo_Price::normalize_fiat_total(WC()->cart->get_total('edit'));
}

function voodoo_vdo_pg_bootstrap_wc_for_rest() {
    if (!function_exists('WC')) {
        return false;
    }

    if (!did_action('woocommerce_init')) {
        WC()->init();
    }

    voodoo_vdo_pg_ensure_wc_session();
    return true;
}

/**
 * Run order writes with shop-manager privileges (guest thank-you REST calls need this).
 *
 * @param callable $callback
 * @return mixed
 */
function voodoo_vdo_pg_with_order_write_context($callback) {
    if (!is_callable($callback)) {
        return false;
    }

    static $depth = 0;

    if ($depth > 0) {
        return call_user_func($callback);
    }

    $previous_id = get_current_user_id();
    $write_user  = 0;

    if ($previous_id && user_can($previous_id, 'edit_shop_orders')) {
        $write_user = (int) $previous_id;
    } else {
        $capable = get_users(array(
            'capability' => 'manage_woocommerce',
            'number'     => 1,
            'fields'     => 'ID',
            'orderby'    => 'ID',
            'order'      => 'ASC',
        ));

        if (!empty($capable[0])) {
            $write_user = (int) $capable[0];
        } else {
            $managers = get_users(array(
                'role__in' => array('administrator', 'shop_manager'),
                'number'   => 1,
                'fields'   => 'ID',
                'orderby'  => 'ID',
                'order'    => 'ASC',
            ));
            if (!empty($managers[0])) {
                $write_user = (int) $managers[0];
            }
        }
    }

    ++$depth;

    if ($write_user > 0) {
        wp_set_current_user($write_user);
    }

    try {
        return call_user_func($callback);
    } finally {
        wp_set_current_user($previous_id);
        --$depth;
    }
}

function voodoo_vdo_pg_rest_live_quote($request) {
    voodoo_vdo_pg_bootstrap_wc_for_rest();

    if (!voodoo_vdo_pg_rate_limit('live_quote', 40, 60)) {
        return new WP_Error('rate_limited', __('Too many requests. Please wait a moment.', 'voodoo-token-payment-gateway'), array('status' => 429));
    }

    $gateway = voodoo_vdo_pg_get_gateway_instance();
    if (!$gateway || 'yes' !== $gateway->enabled) {
        return new WP_Error('gateway_disabled', __('VDO payments are not available.', 'voodoo-token-payment-gateway'), array('status' => 400));
    }

    $order_id  = absint($request->get_param('order_id'));
    $nonce     = sanitize_text_field($request->get_param('nonce'));
    $order_key = sanitize_text_field($request->get_param('key'));
    $refresh   = (bool) $request->get_param('refresh');

    if ($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return new WP_Error('invalid_order', __('Invalid order.', 'voodoo-token-payment-gateway'), array('status' => 404));
        }
        if (!voodoo_vdo_pg_can_access_order($order, $nonce, $order_key)) {
            return new WP_Error('invalid_nonce', __('Invalid nonce.', 'voodoo-token-payment-gateway'), array('status' => 403));
        }

        $quote = $gateway->get_stored_quote($order);
        if (!$quote) {
            return new WP_Error('price_error', __('Payment quote unavailable.', 'voodoo-token-payment-gateway'), array('status' => 500));
        }
        return $quote;
    }

    $currency   = get_woocommerce_currency();
    $fiat_total = voodoo_vdo_pg_get_checkout_cart_total();

    if ($fiat_total <= 0) {
        $fiat_total = Voodoo_Price::normalize_fiat_total($request->get_param('cart_total'));
    }

    if ($fiat_total <= 0) {
        return new WP_Error('empty_cart', __('Cart is empty.', 'voodoo-token-payment-gateway'), array('status' => 400));
    }
    $lcw_code = $gateway->get_option('lcw_coin_code', VOODOO_VDO_PG_LCW_DEFAULT_CODE);
    $api_key  = $gateway->get_option('lcw_api_key');

    $quote = Voodoo_Price::get_payment_quote($fiat_total, $currency, $lcw_code, $api_key, 0, $refresh);
    if (!$quote && $refresh) {
        $quote = Voodoo_Price::get_payment_quote($fiat_total, $currency, $lcw_code, $api_key, 0, false);
    }

    if (!$quote) {
        return new WP_Error('price_error', __('Could not fetch live VDO price.', 'voodoo-token-payment-gateway'), array('status' => 500));
    }

    return $quote;
}

function voodoo_vdo_pg_rest_order_status($request) {
    voodoo_vdo_pg_bootstrap_wc_for_rest();

    if (!voodoo_vdo_pg_rate_limit('order_status', 60, 60)) {
        return new WP_Error('rate_limited', __('Too many requests. Please wait a moment.', 'voodoo-token-payment-gateway'), array('status' => 429));
    }

    $order_id  = absint($request->get_param('order_id'));
    $nonce     = sanitize_text_field($request->get_param('nonce'));
    $order_key = sanitize_text_field($request->get_param('key'));

    if (!$order_id) {
        return new WP_Error('missing_order_id', __('Order ID missing.', 'voodoo-token-payment-gateway'), array('status' => 400));
    }

    $order = wc_get_order($order_id);
    if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
        return new WP_Error('invalid_order', __('Invalid order.', 'voodoo-token-payment-gateway'), array('status' => 404));
    }

    if (!voodoo_vdo_pg_can_access_order($order, $nonce, $order_key)) {
        return new WP_Error('invalid_nonce', __('Invalid nonce.', 'voodoo-token-payment-gateway'), array('status' => 403));
    }

    $gateway = voodoo_vdo_pg_get_gateway_instance();

    if ($order->has_status(array('pending', 'on-hold')) && class_exists('Voodoo_Chain')) {
        // Debounce to avoid hammering external RPC/Scan on every poll (main cause of 502 after payment)
        $check_key = 'voodoo_vdo_status_check_' . $order_id;
        if ( ! get_transient( $check_key ) ) {
            set_transient( $check_key, 1, 10 );

            // Use short timeout for verification calls to fail fast and avoid 502 on slow external APIs
            add_filter('voodoo_vdo_pg_http_timeout', function() { return 6; }, 10);
            voodoo_vdo_pg_with_order_write_context(function () use ($order) {
                if (Voodoo_Chain::verify_single_order($order)) {
                    return;
                }
                if (Voodoo_Chain::sync_order_status_after_payment($order)) {
                    return;
                }
                Voodoo_Chain::force_complete_verified_order($order);
            });
            remove_all_filters('voodoo_vdo_pg_http_timeout');

            if (class_exists('Voodoo_Chain')) {
                Voodoo_Chain::clear_order_cache_public($order_id);
            }
            $order = wc_get_order($order_id);
        }
    }

    $payload = array(
        'status' => $order->get_status(),
        'locked' => true,
    );

    if ($gateway) {
        $quote = $gateway->get_stored_quote($order);
        if ($quote) {
            $payload['amount']     = $quote['amount'];
            $payload['rate']       = $quote['rate'];
            $payload['currency']   = $quote['currency'];
            $payload['fetched_at'] = $quote['fetched_at'];
            $payload['fiat_total'] = $quote['fiat_total'];
        }
    }

    if (empty($payload['amount'])) {
        $payload['amount']   = $order->get_meta('_voodoo_vdo_amount', true);
        $payload['rate']     = $order->get_meta('_voodoo_vdo_rate', true);
        $payload['currency'] = $order->get_meta('_voodoo_vdo_currency', true);
    }

    return $payload;
}

function voodoo_vdo_pg_register_price_client_script() {
    $handle = 'voodoo-vdo-price-client';
    if (wp_script_is($handle, 'registered')) {
        return $handle;
    }

    wp_register_script(
        $handle,
        VOODOO_VDO_PG_URL . 'assets/js/voodoo-price-client.js',
        array(),
        voodoo_vdo_pg_asset_version('assets/js/voodoo-price-client.js'),
        true
    );

    wp_localize_script($handle, 'voodooVdoPriceConfig', array(
        'currency' => get_woocommerce_currency(),
        'quoteUrl' => rest_url('voodoo-vdo/v1/live-quote/'),
    ));

    return $handle;
}

function voodoo_vdo_pg_get_payment_page_order() {
    if (!function_exists('is_wc_endpoint_url')) {
        return null;
    }

    $order_id = 0;
    if (is_wc_endpoint_url('order-received')) {
        global $wp;
        $order_id = isset($wp->query_vars['order-received']) ? absint($wp->query_vars['order-received']) : 0;
    } elseif (is_wc_endpoint_url('order-pay')) {
        $order_id = absint(get_query_var('order-pay'));
    } elseif (is_account_page() && is_wc_endpoint_url('view-order')) {
        $order_id = absint(get_query_var('view-order'));
    }

    if (!$order_id) {
        return null;
    }

    $order = wc_get_order($order_id);
    return ($order && voodoo_vdo_pg_is_plugin_order($order)) ? $order : null;
}

function voodoo_vdo_pg_build_payment_monitor_config($order, $extra = array()) {
    if (!$order instanceof WC_Order) {
        return array();
    }

    $created         = $order->get_date_created();
    $tolerance       = (float) $order->get_meta('_voodoo_vdo_tolerance', true);
    $expected_amount = $order->get_meta('_voodoo_vdo_amount', true);

    return array_merge(array(
        'orderId'         => $order->get_id(),
        'nonce'           => $order->get_meta('_voodoo_vdo_status_nonce', true),
        'orderKey'        => $order->get_order_key(),
        'wallet'          => $order->get_meta('_voodoo_vdo_wallet', true),
        'expectedAmount'  => is_numeric($expected_amount) ? (float) $expected_amount : 0,
        'expectedAmountS' => is_numeric($expected_amount) ? Voodoo_Price::format_amount($expected_amount) : '',
        'tolerance'       => $tolerance > 0 ? $tolerance : 0.99,
        'createdTs'       => $created ? $created->getTimestamp() : 0,
        'token'           => VOODOO_VDO_PG_TOKEN,
        'scanApi'         => VOODOO_VDO_PG_SCAN_API,
        'proxyUrl'        => rest_url('voodoo-vdo/v1/wallet-transfers/'),
        'restUrl'         => rest_url('voodoo-vdo/v1/order-status/'),
        'confirmUrl'      => rest_url('voodoo-vdo/v1/confirm-payment/'),
        'reloadFallback'  => true,
        'reloadDelayMs'   => 1200,
        'reloadMaxAttempts' => 2,
        'release'         => VOODOO_VDO_PG_RELEASE,
        'labels'          => array(
            'waiting'   => __('Waiting for payment…', 'voodoo-token-payment-gateway'),
            'checking'  => __('Checking for your VDO payment…', 'voodoo-token-payment-gateway'),
            'paid'      => __('Payment received — your order is now processing.', 'voodoo-token-payment-gateway'),
            'paidTitle' => __('Payment received', 'voodoo-token-payment-gateway'),
            'paidText'  => __('Thank you. Your VDO payment was received and your order is now being processed.', 'voodoo-token-payment-gateway'),
            'failed'    => __('Payment failed or expired. Contact support if you already sent VDO.', 'voodoo-token-payment-gateway'),
            'underpaid' => __('Payment received but amount is too low. Send the exact locked amount shown above.', 'voodoo-token-payment-gateway'),
            'authError' => __('Payment check could not authenticate. Refresh this page from your order email link.', 'voodoo-token-payment-gateway'),
            'copied'    => __('Copied!', 'voodoo-token-payment-gateway'),
        ),
    ), $extra);
}

/**
 * Inline monitor starts immediately in the thank-you HTML — no refresh or footer wait required.
 */
function voodoo_vdo_pg_render_payment_monitor_inline($order) {
    if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order) || $order->is_paid()) {
        return;
    }

    $monitor_path = VOODOO_VDO_PG_PATH . 'assets/js/payment-status-monitor.js';
    $detect_path  = VOODOO_VDO_PG_PATH . 'assets/js/payment-detect-client.js';

    if (!is_readable($monitor_path) || !is_readable($detect_path)) {
        return;
    }

    $cfg          = voodoo_vdo_pg_build_payment_monitor_config($order);
    static $monitor_body, $detect_body;
    if ( ! $monitor_body ) $monitor_body = file_get_contents($monitor_path);
    if ( ! $detect_body ) $detect_body = file_get_contents($detect_path);

    if (!is_string($monitor_body) || !is_string($detect_body)) {
        return;
    }

    printf(
        '<script id="voodoo-vdo-detect-inline" data-vdo-release="%1$s">/* VDO release %1$s */%2$s</script>',
        esc_attr(VOODOO_VDO_PG_RELEASE),
        $detect_body // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static plugin asset.
    );

    printf(
        '<script id="voodoo-vdo-monitor-inline" data-vdo-release="%1$s">/* VDO release %1$s */%2$s</script>',
        esc_attr(VOODOO_VDO_PG_RELEASE),
        $monitor_body // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static plugin asset.
    );

    printf(
        '<script id="voodoo-vdo-monitor-start">voodooVdoRunPaymentMonitor(%s);</script>',
        wp_json_encode($cfg)
    );

    voodoo_vdo_pg_mark_inline_monitor_rendered($order->get_id());
}

function voodoo_vdo_pg_enqueue_payment_status_assets($order, $extra = array()) {
    if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order)) {
        return;
    }

    $detect_handle  = 'voodoo-vdo-payment-detect';
    $monitor_handle = 'voodoo-vdo-payment-monitor';

    if (!wp_script_is($detect_handle, 'registered')) {
        wp_register_script(
            $detect_handle,
            VOODOO_VDO_PG_URL . 'assets/js/payment-detect-client.js',
            array(),
            voodoo_vdo_pg_asset_version('assets/js/payment-detect-client.js'),
            true
        );
        wp_localize_script($detect_handle, 'voodooVdoDetectConfig', array(
            'scanApi' => VOODOO_VDO_PG_SCAN_API,
            'token'   => VOODOO_VDO_PG_TOKEN,
        ));
    }

    if (!wp_script_is($monitor_handle, 'registered')) {
        wp_register_script(
            $monitor_handle,
            VOODOO_VDO_PG_URL . 'assets/js/payment-status-monitor.js',
            array($detect_handle),
            voodoo_vdo_pg_asset_version('assets/js/payment-status-monitor.js'),
            true
        );
    }

    wp_enqueue_style(
        'voodoo-vdo-payment-status',
        VOODOO_VDO_PG_URL . 'assets/css/payment-status.css',
        array(),
        voodoo_vdo_pg_asset_version('assets/css/payment-status.css')
    );
    wp_enqueue_script($detect_handle);
    wp_enqueue_script($monitor_handle);

    wp_localize_script($monitor_handle, 'voodooVdoStatus', voodoo_vdo_pg_build_payment_monitor_config($order, $extra));
}

function voodoo_vdo_pg_enqueue_frontend_assets() {
    $price_client = voodoo_vdo_pg_register_price_client_script();
    wp_enqueue_script($price_client);
    $gateway      = voodoo_vdo_pg_get_gateway_instance();
    $gateway_on   = $gateway && 'yes' === $gateway->enabled;

    if (function_exists('is_cart') && is_cart() && $gateway_on) {
        wp_enqueue_style('voodoo-vdo-checkout', VOODOO_VDO_PG_URL . 'assets/css/checkout.css', array(), voodoo_vdo_pg_asset_version('assets/css/checkout.css'));
        wp_enqueue_script('jquery');
        wp_enqueue_script(
            'voodoo-vdo-cart-price',
            VOODOO_VDO_PG_URL . 'assets/js/cart-price.js',
            array('jquery', $price_client),
            voodoo_vdo_pg_asset_version('assets/js/cart-price.js'),
            true
        );
        wp_localize_script('voodoo-vdo-cart-price', 'voodooVdoCart', array(
            'quoteUrl'  => rest_url('voodoo-vdo/v1/live-quote/'),
            'currency'  => get_woocommerce_currency(),
            'cartTotal' => voodoo_vdo_pg_get_checkout_cart_total(),
            'labels'    => array(
                'loading'  => __('Calculating VDO price…', 'voodoo-token-payment-gateway'),
                'estimate' => __('Estimated payment:', 'voodoo-token-payment-gateway'),
                'rate'     => __('Live rate:', 'voodoo-token-payment-gateway'),
                'error'    => __('Could not calculate VDO price.', 'voodoo-token-payment-gateway'),
            ),
        ));
    }

    if (function_exists('is_checkout') && is_checkout()) {
        wp_enqueue_style('voodoo-vdo-checkout', VOODOO_VDO_PG_URL . 'assets/css/checkout.css', array(), voodoo_vdo_pg_asset_version('assets/css/checkout.css'));

        if (!is_wc_endpoint_url('order-received')) {
            wp_enqueue_script('jquery');
            wp_enqueue_script(
                'voodoo-vdo-cart-price',
                VOODOO_VDO_PG_URL . 'assets/js/cart-price.js',
                array('jquery', $price_client),
                voodoo_vdo_pg_asset_version('assets/js/cart-price.js'),
                true
            );
            wp_localize_script('voodoo-vdo-cart-price', 'voodooVdoCart', array(
                'quoteUrl'  => rest_url('voodoo-vdo/v1/live-quote/'),
                'currency'  => get_woocommerce_currency(),
                'cartTotal' => voodoo_vdo_pg_get_checkout_cart_total(),
                'labels'    => array(
                    'loading'  => __('Calculating VDO price…', 'voodoo-token-payment-gateway'),
                    'estimate' => __('Estimated payment:', 'voodoo-token-payment-gateway'),
                    'rate'     => __('Live rate:', 'voodoo-token-payment-gateway'),
                    'error'    => __('Could not calculate VDO price.', 'voodoo-token-payment-gateway'),
                ),
            ));

            wp_enqueue_script(
                'voodoo-vdo-checkout-price',
                VOODOO_VDO_PG_URL . 'assets/js/checkout-price.js',
                array('jquery', $price_client),
                voodoo_vdo_pg_asset_version('assets/js/checkout-price.js'),
                true
            );
            $initial_quote = ($gateway && method_exists($gateway, 'get_checkout_live_quote'))
                ? $gateway->get_checkout_live_quote(false)
                : false;

            wp_localize_script('voodoo-vdo-checkout-price', 'voodooVdoCheckout', array(
                'quoteUrl'     => rest_url('voodoo-vdo/v1/live-quote/'),
                'gatewayId'    => 'voodoo-vdo',
                'currency'     => get_woocommerce_currency(),
                'cartTotal'    => voodoo_vdo_pg_get_checkout_cart_total(),
                'initialQuote' => $initial_quote ? $initial_quote : null,
                'labels'       => array(
                    'loading'  => __('Fetching live VDO price…', 'voodoo-token-payment-gateway'),
                    'estimate' => __('Estimated payment:', 'voodoo-token-payment-gateway'),
                    'rate'     => __('Live rate:', 'voodoo-token-payment-gateway'),
                    'error'    => __('Could not fetch live VDO price. Refresh the page or try again.', 'voodoo-token-payment-gateway'),
                ),
            ));
        }
    }

}

function voodoo_vdo_pg_enqueue_payment_page_assets() {
    $payment_order = voodoo_vdo_pg_get_payment_page_order();
    if (
        $payment_order &&
        !$payment_order->is_paid() &&
        !voodoo_vdo_pg_inline_monitor_rendered($payment_order->get_id())
    ) {
        voodoo_vdo_pg_enqueue_payment_status_assets($payment_order);
    }
}

/**
 * Footer fallback: start the monitor if inline scripts were stripped by a page cache.
 */
function voodoo_vdo_pg_payment_monitor_footer_fallback() {
    if (!function_exists('is_wc_endpoint_url')) {
        return;
    }

    if (!is_wc_endpoint_url('order-received') && !is_wc_endpoint_url('order-pay')) {
        return;
    }

    $order = voodoo_vdo_pg_get_payment_page_order();
    if (!$order || !voodoo_vdo_pg_is_plugin_order($order) || $order->is_paid()) {
        return;
    }

    if (!voodoo_vdo_pg_inline_monitor_rendered($order->get_id())) {
        voodoo_vdo_pg_enqueue_payment_status_assets($order);
    }

    $cfg = voodoo_vdo_pg_build_payment_monitor_config($order);
    printf(
        '<script id="voodoo-vdo-monitor-fallback">(function(){var w=document.getElementById("voodoo-vdo-payment-wrapper");if(!w||typeof voodooVdoRunPaymentMonitor!=="function"){return;}var k="voodooVdoMonitorBoot_%1$d";if(window[k]){return;}window[k]=1;voodooVdoRunPaymentMonitor(%2$s);})();</script>',
        (int) $order->get_id(),
        wp_json_encode($cfg)
    );
}

function voodoo_vdo_pg_prevent_payment_page_cache() {
    if (!function_exists('is_wc_endpoint_url')) {
        return;
    }

    if (!is_wc_endpoint_url('order-received') && !is_wc_endpoint_url('order-pay')) {
        return;
    }

    $payment_order = voodoo_vdo_pg_get_payment_page_order();
    if (!$payment_order || $payment_order->is_paid()) {
        return;
    }

    if (!defined('DONOTCACHEPAGE')) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        define('DONOTCACHEPAGE', true);
    }
    if (!defined('LSCACHE_NO_CACHE')) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        define('LSCACHE_NO_CACHE', true);
    }
    if (!defined('DONOTCACHEOBJECT')) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        define('DONOTCACHEOBJECT', true);
    }

    nocache_headers();
}

function voodoo_vdo_pg_payment_page_cache_meta() {
    if (!function_exists('is_wc_endpoint_url')) {
        return;
    }

    if (!is_wc_endpoint_url('order-received') && !is_wc_endpoint_url('order-pay')) {
        return;
    }

    $payment_order = voodoo_vdo_pg_get_payment_page_order();
    if (!$payment_order || $payment_order->is_paid()) {
        return;
    }

    echo '<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate, max-age=0" />' . "\n";
    echo '<meta http-equiv="Pragma" content="no-cache" />' . "\n";
}

function voodoo_vdo_pg_send_payment_page_nocache_headers() {
    if (!function_exists('is_wc_endpoint_url')) {
        return;
    }

    if (!is_wc_endpoint_url('order-received') && !is_wc_endpoint_url('order-pay')) {
        return;
    }

    $payment_order = voodoo_vdo_pg_get_payment_page_order();
    if (!$payment_order || $payment_order->is_paid()) {
        return;
    }

    if (headers_sent()) {
        return;
    }

    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Vary: Cookie');
    header('CDN-Cache-Control: no-store');
    header('Cloudflare-CDN-Cache-Control: no-store');
}

function voodoo_vdo_pg_render_admin_order_payment_details($order) {
    if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order) || !class_exists('Voodoo_Chain')) {
        return;
    }

    $summary = Voodoo_Chain::get_payment_summary($order);
    if (empty($summary)) {
        return;
    }

    echo '<div class="voodoo-vdo-admin-order-panel" style="margin-top:1.5em;padding:1em;border:1px solid #dcdcde;background:#fff;">';
    echo '<h3>' . esc_html__('Voodoo Token (VDO) Payment', 'voodoo-token-payment-gateway') . '</h3>';
    echo '<p><strong>' . esc_html__('Locked amount:', 'voodoo-token-payment-gateway') . '</strong> ';
    echo esc_html(Voodoo_Price::format_amount($summary['expected_vdo'])) . ' VDO</p>';

    if ($summary['rate'] > 0 && '' !== $summary['currency']) {
        echo '<p><strong>' . esc_html__('Rate at order time:', 'voodoo-token-payment-gateway') . '</strong> ';
        echo esc_html(Voodoo_Price::format_rate($summary['rate'], $summary['currency'])) . '</p>';
    }

    if ($summary['received_vdo'] > 0) {
        echo '<p><strong>' . esc_html__('Received:', 'voodoo-token-payment-gateway') . '</strong> ';
        echo esc_html(Voodoo_Price::format_amount($summary['received_vdo'])) . ' VDO</p>';
    }

    if (!empty($summary['paid_at_label'])) {
        echo '<p><strong>' . esc_html__('Paid at:', 'voodoo-token-payment-gateway') . '</strong> ';
        echo esc_html($summary['paid_at_label']) . '</p>';
    }

    if (!empty($summary['tx_hash'])) {
        echo '<p><strong>' . esc_html__('Transaction hash:', 'voodoo-token-payment-gateway') . '</strong><br />';
        echo '<code style="word-break:break-all;">' . esc_html($summary['tx_hash']) . '</code></p>';
        if (!empty($summary['explorer_url'])) {
            echo '<p><a href="' . esc_url($summary['explorer_url']) . '" target="_blank" rel="noopener noreferrer">';
            echo esc_html__('View on PulseChain Scan', 'voodoo-token-payment-gateway') . '</a></p>';
        }
    } elseif ($order->has_status(array('on-hold', 'pending'))) {
        echo '<p><em>' . esc_html__('Awaiting on-chain VDO payment.', 'voodoo-token-payment-gateway') . '</em></p>';
    }

    echo '</div>';
}

function voodoo_vdo_pg_render_customer_order_payment_details($order) {
    if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order) || !class_exists('Voodoo_Chain')) {
        return;
    }

    if (!$order->is_paid() && !$order->has_status(array('processing', 'completed'))) {
        return;
    }

    $summary = Voodoo_Chain::get_payment_summary($order);
    if (empty($summary['received_vdo']) && empty($summary['tx_hash'])) {
        return;
    }

    echo '<section class="voodoo-vdo-order-payment-details">';
    echo '<h2>' . esc_html__('VDO payment details', 'voodoo-token-payment-gateway') . '</h2>';
    echo '<table class="woocommerce-table shop_table voodoo-vdo-payment-table"><tbody>';

    if ($summary['received_vdo'] > 0) {
        echo '<tr><th>' . esc_html__('Paid in VDO', 'voodoo-token-payment-gateway') . '</th><td>';
        echo esc_html(Voodoo_Price::format_amount($summary['received_vdo'])) . ' VDO</td></tr>';
    }

    if ($summary['rate'] > 0 && '' !== $summary['currency']) {
        echo '<tr><th>' . esc_html__('VDO rate at order time', 'voodoo-token-payment-gateway') . '</th><td>';
        echo esc_html(Voodoo_Price::format_rate($summary['rate'], $summary['currency'])) . '</td></tr>';
    }

    if (!empty($summary['tx_hash'])) {
        echo '<tr><th>' . esc_html__('Transaction hash', 'voodoo-token-payment-gateway') . '</th><td>';
        echo '<code style="word-break:break-all;">' . esc_html($summary['tx_hash']) . '</code>';
        if (!empty($summary['explorer_url'])) {
            echo '<br /><a href="' . esc_url($summary['explorer_url']) . '" target="_blank" rel="noopener noreferrer">';
            echo esc_html__('View on PulseChain Scan', 'voodoo-token-payment-gateway') . '</a>';
        }
        echo '</td></tr>';
    }

    echo '</tbody></table></section>';
}

function voodoo_vdo_pg_register_block_script() {
    if (!function_exists('WC') || !WC()->payment_gateways()) {
        return;
    }

    $price_client = voodoo_vdo_pg_register_price_client_script();
    $handle       = 'voodoo-vdo-block-support';
    if (wp_script_is($handle, 'registered')) {
        return;
    }

    wp_register_script(
        $handle,
        VOODOO_VDO_PG_URL . 'assets/js/block-checkout.js',
        array('wc-blocks-registry', 'wp-element', $price_client),
        voodoo_vdo_pg_asset_version('assets/js/block-checkout.js'),
        true
    );

    $gateway      = voodoo_vdo_pg_get_gateway_instance();
    $initial_quote = ($gateway && method_exists($gateway, 'get_checkout_live_quote')) ? $gateway->get_checkout_live_quote(false) : false;

    wp_localize_script($handle, 'voodooVdoData', array(
        'id'          => 'voodoo-vdo',
        'label'       => $gateway ? $gateway->get_title() : 'Voodoo Token (VDO)',
        'description' => $gateway ? wp_kses_post($gateway->get_description()) : '',
        'icon_url'    => $gateway && method_exists($gateway, 'get_icon_url') ? $gateway->get_icon_url() : '',
        'quote'       => array(
            'url'          => rest_url('voodoo-vdo/v1/live-quote/'),
            'currency'     => get_woocommerce_currency(),
            'initialQuote' => $initial_quote ? $initial_quote : null,
            'labels'       => array(
                'loading'  => __('Fetching live VDO price…', 'voodoo-token-payment-gateway'),
                'estimate' => __('Estimated payment:', 'voodoo-token-payment-gateway'),
                'rate'     => __('Live rate:', 'voodoo-token-payment-gateway'),
                'error'    => __('Could not fetch live VDO price. Refresh the page or try again.', 'voodoo-token-payment-gateway'),
            ),
        ),
    ));
}