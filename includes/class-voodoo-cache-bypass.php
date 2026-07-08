<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_Cache_Bypass {

    public static function init() {
        add_action('template_redirect', array(__CLASS__, 'maybe_bust_page_cache'), 0);
        add_action('template_redirect', array(__CLASS__, 'disable_page_cache'), 1);
        add_action('send_headers', array(__CLASS__, 'send_nocache_headers'), 0);
        add_action('litespeed_init', array(__CLASS__, 'litespeed_nocache'));
        add_filter('rocket_cache_reject_uri', array(__CLASS__, 'wp_rocket_reject_uris'));
        add_filter('wp_super_cache_skip_cache', array(__CLASS__, 'super_cache_skip'));
    }

    public static function is_live_payment_request() {
        if (!function_exists('is_wc_endpoint_url')) {
            return false;
        }

        if (!is_wc_endpoint_url('order-received') && !is_wc_endpoint_url('order-pay')) {
            return false;
        }

        $order = voodoo_vdo_pg_get_payment_page_order();
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return false;
        }

        return true;
    }

    public static function is_unpaid_live_payment_request() {
        $order = voodoo_vdo_pg_get_payment_page_order();
        return self::is_live_payment_request()
            && $order
            && !$order->is_paid()
            && !$order->has_status(array('processing', 'completed'));
    }

    /**
     * Redirect once with a unique query arg so CDNs treat each visit as uncached.
     */
    public static function maybe_bust_page_cache() {
        if (!self::is_live_payment_request()) {
            return;
        }

        if ( ! empty( wp_unslash( $_GET['_vdo_live'] ?? '' ) ) ) {
            return;
        }

        if (!self::is_unpaid_live_payment_request()) {
            return;
        }

        $order  = voodoo_vdo_pg_get_payment_page_order();
        $target = add_query_arg(
            '_vdo_live',
            (string) $order->get_id() . '-' . time(),
            remove_query_arg(array('vdo_paid'))
        );
        wp_safe_redirect($target);
        exit;
    }

    public static function disable_page_cache() {
        if (!self::is_live_payment_request()) {
            return;
        }

        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
            define('DONOTCACHEPAGE', true);
        }
        if (!defined('DONOTCACHEDEVICE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
            define('DONOTCACHEDEVICE', true);
        }
        if (!defined('DONOTCACHEOBJECT')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
            define('DONOTCACHEOBJECT', true);
        }
        if (!defined('LSCACHE_NO_CACHE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
            define('LSCACHE_NO_CACHE', true);
        }

        nocache_headers();
    }

    public static function send_nocache_headers() {
        if (!self::is_live_payment_request() || headers_sent()) {
            return;
        }

        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Vary: Cookie, Accept-Encoding');
        header('X-Voodoo-VDO-Live: 1');
        header('CDN-Cache-Control: no-store');
        header('Cloudflare-CDN-Cache-Control: no-store');
    }

    public static function litespeed_nocache() {
        if (self::is_live_payment_request()) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            do_action('litespeed_control_set_nocache', 'voodoo vdo live payment');
        }
    }

    public static function wp_rocket_reject_uris($uris) {
        if (!is_array($uris)) {
            $uris = array();
        }

        $uris[] = '/checkout/order-received/(.*)';
        $uris[] = '/.*/order-received/(.*)';

        return $uris;
    }

    public static function super_cache_skip($skip) {
        if (self::is_live_payment_request()) {
            return true;
        }

        return $skip;
    }
}