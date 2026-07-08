<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_Order_Messaging {

    public static function init() {
        add_action('template_redirect', array(__CLASS__, 'early_verify_payment_order'), 1);
        add_filter('woocommerce_thankyou_order_received_title', array(__CLASS__, 'thankyou_title'), 10, 2);
        add_filter('woocommerce_thankyou_order_received_text', array(__CLASS__, 'thankyou_text'), 10, 2);
        add_filter('woocommerce_email_subject_customer_on_hold_order', array(__CLASS__, 'on_hold_email_subject'), 10, 2);
        add_filter('woocommerce_email_heading_customer_on_hold_order', array(__CLASS__, 'on_hold_email_heading'), 10, 2);
        add_filter('woocommerce_email_additional_content_customer_on_hold_order', array(__CLASS__, 'on_hold_email_extra'), 10, 3);
    }

    /**
     * Verify blockchain payment before the thank-you template renders its header.
     */
    public static function early_verify_payment_order() {
        if (!function_exists('is_wc_endpoint_url')) {
            return;
        }

        $on_payment_page = is_wc_endpoint_url('order-received')
            || is_wc_endpoint_url('order-pay')
            || (is_account_page() && is_wc_endpoint_url('view-order'));

        if (!$on_payment_page) {
            return;
        }

        $order = voodoo_vdo_pg_get_payment_page_order();
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order) || $order->is_paid()) {
            return;
        }

        // Quick exit for speed: if tx already recorded, no need heavy check on page load
        if ( $order->get_meta('_voodoo_vdo_tx_hash', true) ) {
            return;
        }

        if (!class_exists('Voodoo_Chain')) {
            return;
        }

        if ( ! empty( wp_unslash( $_GET['vdo_paid'] ?? '' ) ) ) {
            // Only do the (potentially slow) on-chain force when the JS monitor has detected payment
            // and triggered a reload with the vdo_paid flag.
            // Use short timeout for the external calls to fail fast (prevents 502 when RPC/Scan is slow).
            add_filter('voodoo_vdo_pg_http_timeout', function() { return 5; }, 10);

            $verify = function () use ($order) {
                Voodoo_Chain::force_complete_verified_order($order);
            };

            if (class_exists('Voodoo_Safety')) {
                Voodoo_Safety::safe_call($verify);
            } elseif (function_exists('voodoo_vdo_pg_with_order_write_context')) {
                voodoo_vdo_pg_with_order_write_context($verify);
            } else {
                $verify();
            }

            remove_all_filters('voodoo_vdo_pg_http_timeout');
        } else {
            // Normal load: skip heavy on-chain verification here to prevent slow page loads / 502s.
            // The JavaScript monitor will handle detection and status updates (and will reload with vdo_paid when paid).
            // We still set a lightweight verified order if the order is already marked paid in meta.
            if ( $order->get_meta('_voodoo_vdo_tx_hash', true) || $order->is_paid() ) {
                $GLOBALS['voodoo_vdo_pg_verified_order'] = $order;
            }
        }

        $order_id = (int) $order->get_id();
        if (class_exists('Voodoo_Chain')) {
            Voodoo_Chain::clear_order_cache_public($order_id);
        }

        if (function_exists('wc_get_order')) {
            $fresh = wc_get_order($order_id);
            if ($fresh && ($fresh->is_paid() || $fresh->has_status(array('processing', 'completed')))) {
                $GLOBALS['voodoo_vdo_pg_verified_order'] = $fresh;
            }
        }
    }

    /**
     * @param WC_Order|false $order
     * @return WC_Order|false
     */
    protected static function resolve_order($order) {
        if ($order instanceof WC_Order) {
            if (
                isset($GLOBALS['voodoo_vdo_pg_verified_order']) &&
                $GLOBALS['voodoo_vdo_pg_verified_order'] instanceof WC_Order &&
                (int) $GLOBALS['voodoo_vdo_pg_verified_order']->get_id() === (int) $order->get_id()
            ) {
                return $GLOBALS['voodoo_vdo_pg_verified_order'];
            }
            return $order;
        }
        return false;
    }

    protected static function is_paid_vdo_order($order) {
        return $order->is_paid() || $order->has_status(array('processing', 'completed'));
    }

    public static function thankyou_title($title, $order) {
        $order = self::resolve_order($order);
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return $title;
        }

        if (self::is_paid_vdo_order($order)) {
            return __('Payment received', 'voodoo-token-payment-gateway');
        }

        return __('Awaiting VDO payment', 'voodoo-token-payment-gateway');
    }

    public static function thankyou_text($text, $order) {
        $order = self::resolve_order($order);
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return $text;
        }

        if (self::is_paid_vdo_order($order)) {
            return __('Thank you. Your VDO payment was received and your order is now being processed.', 'voodoo-token-payment-gateway');
        }

        return __('Your order is placed but not paid yet. Send the exact VDO amount shown below on PulseChain to complete your order.', 'voodoo-token-payment-gateway');
    }

    public static function on_hold_email_subject($subject, $order) {
        if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order) || self::is_paid_vdo_order($order)) {
            return $subject;
        }

        return sprintf(
            /* translators: %s: order number */
            __('[%s] Complete your VDO payment', 'voodoo-token-payment-gateway'),
            $order->get_order_number()
        );
    }

    public static function on_hold_email_heading($heading, $order) {
        if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order) || self::is_paid_vdo_order($order)) {
            return $heading;
        }

        return __('Awaiting your VDO payment', 'voodoo-token-payment-gateway');
    }

    public static function on_hold_email_extra($content, $order, $email) {
        if (!$order instanceof WC_Order || !voodoo_vdo_pg_is_plugin_order($order) || self::is_paid_vdo_order($order)) {
            return $content;
        }

        $amount  = $order->get_meta('_voodoo_vdo_amount', true);
        $wallet  = $order->get_meta('_voodoo_vdo_wallet', true);
        $pay_url = $order->get_checkout_order_received_url();

        if (!$amount || !$wallet || !$pay_url) {
            return $content;
        }

        $extra = sprintf(
            /* translators: 1: VDO amount, 2: wallet address, 3: payment page URL */
            __("Your order is not paid yet.\n\nSend exactly %1\$s VDO on PulseChain to:\n%2\$s\n\nOpen your payment page to view the QR code:\n%3\$s", 'voodoo-token-payment-gateway'),
            Voodoo_Price::format_amount($amount),
            $wallet,
            $pay_url
        );

        return '' !== (string) $content ? $content . "\n\n" . $extra : $extra;
    }
}