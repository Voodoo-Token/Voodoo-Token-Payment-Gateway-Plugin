<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_VDO_Payment_Gateway extends WC_Payment_Gateway {

    public function __construct() {
        $this->id                 = 'voodoo-vdo';
        $this->method_title       = __('Voodoo Token (VDO) — PulseChain', 'voodoo-token-payment-gateway');
        $this->method_description = __('Accept VDO payments on PulseChain. Merchant wallet, LiveCoinWatch pricing, automatic on-chain verification.', 'voodoo-token-payment-gateway');
        $this->has_fields         = true;
        $this->supports           = array('products');

        $this->init_form_fields();
        $this->init_settings();

        $this->icon        = $this->get_option('icon_url');
        $this->title       = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled     = $this->get_option('enabled');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'render_payment_instructions'));
        add_action('woocommerce_pay_order_before_payment', array($this, 'render_payment_instructions'));
        add_action('woocommerce_order_details_after_order_table', array($this, 'render_payment_instructions_from_order'), 5);
        add_action('woocommerce_cart_totals_after_order_total', array($this, 'render_cart_vdo_row'));
        add_action('woocommerce_review_order_after_order_total', array($this, 'render_cart_vdo_row'));
    }

    public function render_cart_vdo_row() {
        if (!$this->is_available()) {
            return;
        }

        echo '<tr class="voodoo-vdo-cart-row">';
        echo '<th>' . esc_html__('Estimated in VDO', 'voodoo-token-payment-gateway') . '</th>';
        echo '<td data-title="' . esc_attr__('Estimated in VDO', 'voodoo-token-payment-gateway') . '">';
        echo '<div class="voodoo-vdo-cart-quote voodoo-vdo-checkout-quote" aria-live="polite">';
        echo '<span class="voodoo-vdo-quote-loading">' . esc_html__('Calculating VDO price…', 'voodoo-token-payment-gateway') . '</span>';
        echo '</div></td></tr>';
    }

    public function should_show_payment_screen() {
        if (is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay')) {
            return true;
        }
        if (is_account_page() && is_wc_endpoint_url('view-order')) {
            return true;
        }
        return false;
    }

    public function render_payment_instructions_from_order($order) {
        if (!$this->should_show_payment_screen()) {
            return;
        }
        $order_id = is_numeric($order) ? (int) $order : (is_a($order, 'WC_Order') ? $order->get_id() : 0);
        if ($order_id) {
            $this->render_payment_instructions($order_id);
        }
    }

    public function is_order_amount_locked($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        return $order && 'yes' === $order->get_meta('_voodoo_vdo_amount_locked', true);
    }

    /**
     * Returns true only if this specific order has its own VDO payment data recorded.
     * Prevents showing previous order's payment info on new orders.
     */
    public function order_has_vdo_payment_data($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order) {
            return false;
        }
        $tx = (string) $order->get_meta('_voodoo_vdo_tx_hash', true);
        $received = $order->get_meta('_voodoo_vdo_received_amount', true);
        return !empty($tx) || (is_numeric($received) && (float)$received > 0);
    }

    /**
     * Return the locked quote stored on the order.
     *
     * @return array|false
     */
    public function get_stored_quote($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order) {
            return false;
        }

        $amount = $order->get_meta('_voodoo_vdo_amount', true);
        if ('' === $amount || null === $amount) {
            return false;
        }

        return array(
            'amount'     => (float) $amount,
            'rate'       => (float) $order->get_meta('_voodoo_vdo_rate', true),
            'currency'   => $order->get_meta('_voodoo_vdo_currency', true),
            'code'       => $this->get_option('lcw_coin_code', VOODOO_VDO_PG_LCW_DEFAULT_CODE),
            'fetched_at' => (int) $order->get_meta('_voodoo_vdo_rate_updated_at', true),
            'fiat_total' => (float) $order->get_total(),
            'locked'     => true,
        );
    }

    /**
     * Calculate and optionally persist a quote. Locked orders never recalculate.
     *
     * @return array|false
     */
    public function sync_order_vdo_amount($order, $force_refresh = true) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order) {
            return false;
        }

        if ($this->is_order_amount_locked($order)) {
            return $this->get_stored_quote($order);
        }

        $quote = Voodoo_Price::get_payment_quote(
            $order->get_total(),
            $order->get_currency(),
            $this->get_option('lcw_coin_code', VOODOO_VDO_PG_LCW_DEFAULT_CODE),
            $this->get_option('lcw_api_key'),
            $order->get_id(),
            $force_refresh
        );

        if (!$quote) {
            return false;
        }

        $order->update_meta_data('_voodoo_vdo_amount', $quote['amount']);
        $order->update_meta_data('_voodoo_vdo_rate', $quote['rate']);
        $order->update_meta_data('_voodoo_vdo_currency', $quote['currency']);
        $order->update_meta_data('_voodoo_vdo_rate_updated_at', $quote['fetched_at']);
        $order->save();

        return $quote;
    }

    public function init_form_fields() {
        // Build timezone dropdown options dynamically from PHP's available timezones
        $tz_options = array(
            '' => __( 'Site Default (use WordPress timezone)', 'voodoo-token-payment-gateway' ),
        );
        if ( class_exists( 'DateTimeZone' ) ) {
            $identifiers = DateTimeZone::listIdentifiers( DateTimeZone::ALL );
            foreach ( $identifiers as $tz ) {
                $tz_options[ $tz ] = $tz;
            }
        }

        $this->form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'voodoo-token-payment-gateway'),
                'type'    => 'checkbox',
                'label'   => __('Enable Voodoo Token payments', 'voodoo-token-payment-gateway'),
                'default' => 'no',
            ),
            'title' => array(
                'title'       => __('Title', 'voodoo-token-payment-gateway'),
                'type'        => 'text',
                'description' => __('Shown at checkout.', 'voodoo-token-payment-gateway'),
                'default'     => __('Pay with Voodoo Token (VDO)', 'voodoo-token-payment-gateway'),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __('Description', 'voodoo-token-payment-gateway'),
                'type'        => 'textarea',
                'description' => __('Shown at checkout.', 'voodoo-token-payment-gateway'),
                'default'     => __('Pay with VDO on PulseChain. Send the exact amount to the address shown after placing your order.', 'voodoo-token-payment-gateway'),
                'desc_tip'    => true,
            ),
            'merchant_wallet' => array(
                'title'       => __('Merchant Wallet Address', 'voodoo-token-payment-gateway'),
                'type'        => 'text',
                'description' => __('Your PulseChain wallet address where VDO payments are received.', 'voodoo-token-payment-gateway'),
                'default'     => '',
                'desc_tip'    => true,
            ),
            'lcw_api_key' => array(
                'title'       => __('LiveCoinWatch API Key', 'voodoo-token-payment-gateway'),
                'type'        => 'password',
                'description' => __('Required for live VDO pricing via LiveCoinWatch. You can also define VOODOO_VDO_PG_LCW_DEFAULT_KEY in wp-config.php.', 'voodoo-token-payment-gateway'),
                'default'     => '',
            ),
            'lcw_coin_code' => array(
                'title'       => __('LiveCoinWatch Coin Code', 'voodoo-token-payment-gateway'),
                'type'        => 'text',
                'description' => __('VDO for Voodoo Token (POST body: {"currency":"USD","code":"VDO","meta":true}).', 'voodoo-token-payment-gateway'),
                'default'     => defined('VOODOO_VDO_PG_LCW_DEFAULT_CODE') ? VOODOO_VDO_PG_LCW_DEFAULT_CODE : 'VDO',
                'desc_tip'    => true,
            ),
            'tolerance_percentage' => array(
                'title'       => __('Underpaid Tolerance', 'voodoo-token-payment-gateway'),
                'type'        => 'select',
                'description' => __('Accept payment if customer sends slightly less than required (recommended 1%+).', 'voodoo-token-payment-gateway'),
                'default'     => '0.99',
                'options'     => array(
                    '1'    => '0%',
                    '0.99' => '1%',
                    '0.98' => '2%',
                    '0.97' => '3%',
                    '0.96' => '4%',
                    '0.95' => '5%',
                    '0.90' => '10%',
                ),
            ),
            'payment_window' => array(
                'title'       => __('Payment Window (minutes)', 'voodoo-token-payment-gateway'),
                'type'        => 'number',
                'description' => __('Order is cancelled if unpaid after this time.', 'voodoo-token-payment-gateway'),
                'default'     => '60',
                'custom_attributes' => array('min' => '10', 'max' => '1440'),
            ),
            'icon_url' => array(
                'title'       => __('Icon URL', 'voodoo-token-payment-gateway'),
                'type'        => 'url',
                'description' => __('Logo shown at checkout (defaults to LiveCoinWatch VDO icon).', 'voodoo-token-payment-gateway'),
                'default'     => defined('VOODOO_VDO_PG_LCW_DEFAULT_ICON') ? VOODOO_VDO_PG_LCW_DEFAULT_ICON : '',
            ),
            'logo_size' => array(
                'title'       => __('VDO Logo Size (px)', 'voodoo-token-payment-gateway'),
                'type'        => 'number',
                'description' => __('Size (width) of the VDO logo shown in the checkout payment method list. Useful for custom checkout layouts where the default may appear too large.', 'voodoo-token-payment-gateway'),
                'default'     => '32',
                'custom_attributes' => array( 'min' => '16', 'max' => '128', 'step' => '1' ),
                'desc_tip'    => true,
            ),
            'display_timezone' => array(
                'title'       => __('Display Timezone', 'voodoo-token-payment-gateway'),
                'type'        => 'select',
                'description' => __('Select the timezone used to display payment deadlines, paid times, and other VDO-related dates on the checkout and thank-you pages.', 'voodoo-token-payment-gateway'),
                'default'     => '',
                'options'     => $tz_options,
                'desc_tip'    => true,
            ),
        );
    }

    public function process_admin_options() {
        if (
            !isset($_POST['_wpnonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'woocommerce-settings')
        ) {
            WC_Admin_Settings::add_error(__('Nonce verification failed.', 'voodoo-token-payment-gateway'));
            return false;
        }

        $field  = $this->plugin_id . $this->id . '_merchant_wallet';
        $wallet = isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';

        $enabled_field = $this->plugin_id . $this->id . '_enabled';
        $will_enable   = isset($_POST[$enabled_field]);

        $api_field = $this->plugin_id . $this->id . '_lcw_api_key';
        if (isset($_POST[$api_field]) && '' === sanitize_text_field(wp_unslash($_POST[$api_field]))) {
            unset($_POST[$api_field]);
        }

        if ($will_enable || $this->get_option('enabled') === 'yes') {
            if (!$this->is_valid_wallet($wallet)) {
                WC_Admin_Settings::add_error(__('Please enter a valid PulseChain wallet address (0x + 40 hex characters).', 'voodoo-token-payment-gateway'));
                return false;
            }
        }

        return parent::process_admin_options();
    }

    public function is_valid_wallet($address) {
        return (bool) preg_match('/^0x[a-fA-F0-9]{40}$/', $address);
    }

    public function is_available() {
        if ('yes' !== $this->enabled) {
            return false;
        }
        if (!$this->is_valid_wallet($this->get_option('merchant_wallet'))) {
            return false;
        }
        return parent::is_available();
    }

    public function get_icon_url() {
        $url = esc_url($this->get_option('icon_url'));
        return $url ? $url : '';
    }

    /**
     * Always return the logo/icon so it shows in the WooCommerce payment methods table,
     * even when the gateway is not yet enabled.
     */
    public function get_icon() {
        $icon_url = $this->get_icon_url();
        if ( ! $icon_url ) {
            return '';
        }

        $size = absint( $this->get_option( 'logo_size', 32 ) );
        if ( $size < 16 ) {
            $size = 32;
        }

        $icon = '<img src="' . esc_url( $icon_url ) . '" alt="' . esc_attr( $this->get_title() ) . '" style="width: ' . esc_attr( $size ) . 'px; height: auto; vertical-align: middle; display: inline-block;" />';

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
    }

    public function get_display_timezone() {
        $tz = sanitize_text_field( $this->get_option( 'display_timezone', '' ) );
        if ( $tz ) {
            // Basic validation
            try {
                new DateTimeZone( $tz );
                return $tz;
            } catch ( Exception $e ) {
                // fall through to default
            }
        }
        return wp_timezone_string();
    }

    public function format_vdo_datetime( $timestamp, $with_date = true ) {
        $ts = absint( $timestamp );
        if ( ! $ts ) {
            return '';
        }

        $tz_string = $this->get_display_timezone();
        $tz = null;
        try {
            $tz = new DateTimeZone( $tz_string );
        } catch ( Exception $e ) {
            $tz = wp_timezone();
        }

        $format = $with_date
            ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' )
            : get_option( 'time_format' );

        return wp_date( $format, $ts, $tz );
    }

    /**
     * @return array|false
     */
    public function get_checkout_live_quote($force_refresh = false) {
        if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
            return false;
        }

        WC()->cart->calculate_totals();
        $fiat_total = Voodoo_Price::normalize_fiat_total(WC()->cart->get_total('edit'));
        if ($fiat_total <= 0) {
            return false;
        }

        return Voodoo_Price::get_payment_quote(
            $fiat_total,
            get_woocommerce_currency(),
            $this->get_option('lcw_coin_code', VOODOO_VDO_PG_LCW_DEFAULT_CODE),
            $this->get_option('lcw_api_key'),
            0,
            $force_refresh
        );
    }

    /**
     * @param array|false $quote
     */
    public function render_checkout_quote_inner_html($quote) {
        if (!$quote || empty($quote['amount']) || empty($quote['rate'])) {
            return '<span class="voodoo-vdo-quote-loading">' . esc_html__('Fetching live VDO price…', 'voodoo-token-payment-gateway') . '</span>';
        }

        $amount   = Voodoo_Price::format_amount($quote['amount']);
        $rate     = Voodoo_Price::format_rate($quote['rate'], $quote['currency']);
        $updated  = !empty($quote['fetched_at']) ? date_i18n(get_option('time_format'), (int) $quote['fetched_at']) : '';

        ob_start();
        ?>
        <p class="voodoo-vdo-quote-estimate">
            <strong><?php esc_html_e('Estimated payment:', 'voodoo-token-payment-gateway'); ?></strong>
            <span class="voodoo-vdo-quote-amount"><?php echo esc_html($amount); ?> VDO</span>
        </p>
        <p class="voodoo-vdo-quote-rate">
            <span><?php esc_html_e('Live rate:', 'voodoo-token-payment-gateway'); ?></span>
            <strong><?php echo esc_html($rate); ?></strong>
        </p>
        <p class="voodoo-vdo-quote-note"><small><?php esc_html_e('Final VDO amount is locked when you place your order.', 'voodoo-token-payment-gateway'); ?></small></p>
        <?php if ($updated) : ?>
            <p class="voodoo-vdo-quote-updated"><small><?php echo esc_html($updated); ?></small></p>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }

    public function payment_fields() {
        if ($this->description) {
            echo wp_kses_post(wpautop(wptexturize($this->description)));
        }
        echo '<p class="voodoo-vdo-checkout-hint"><small>' . esc_html__(
            'Live estimate below. Click Place order to lock the VDO amount and receive the payment address + QR code.',
            'voodoo-token-payment-gateway'
        ) . '</small></p>';
        echo '<div id="voodoo-vdo-checkout-quote" class="voodoo-vdo-checkout-quote voodoo-vdo-quote-ready" aria-live="polite">';

        $quote = false;
        try {
            $quote = $this->get_checkout_live_quote();
        } catch (Throwable $e) {
            Voodoo_Logger::warning('Checkout VDO quote render failed', array(
                'message' => $e->getMessage(),
            ));
        }

        echo wp_kses_post($this->render_checkout_quote_inner_html($quote));
        echo '</div>';
    }

    public function process_payment($order_id) {
        try {
            $order = wc_get_order($order_id);
            if (!$order) {
                return $this->payment_failure(__('Invalid order.', 'voodoo-token-payment-gateway'));
            }

            $wallet = $this->get_option('merchant_wallet');
            if (!$this->is_valid_wallet($wallet)) {
                return $this->payment_failure(__('VDO payment is not configured. Contact the store admin.', 'voodoo-token-payment-gateway'));
            }

            $quote = $this->sync_order_vdo_amount($order, true);
            if (!$quote) {
                return $this->payment_failure(__('Could not fetch live VDO price. Please try again shortly.', 'voodoo-token-payment-gateway'));
            }

            $vdo_amount   = $quote['amount'];
            $rate         = $quote['rate'];
            $currency     = $quote['currency'];
            $window_mins  = max(10, (int) $this->get_option('payment_window', 60));
            $tolerance    = (float) $this->get_option('tolerance_percentage', 0.99);
            $status_nonce = wp_hash('voodoo_vdo_status_' . $order_id . '|' . wp_generate_password(12, false));

            $order->update_meta_data('_voodoo_vdo_wallet', $wallet);
            $order->update_meta_data('_voodoo_vdo_amount', $vdo_amount);
            $order->update_meta_data('_voodoo_vdo_rate', $rate);
            $order->update_meta_data('_voodoo_vdo_currency', $currency);
            $order->update_meta_data('_voodoo_vdo_rate_updated_at', $quote['fetched_at']);
            $order->update_meta_data('_voodoo_vdo_amount_locked', 'yes');
            $order->update_meta_data('_voodoo_vdo_tolerance', $tolerance);
            $order->update_meta_data('_voodoo_vdo_expires_at', time() + ($window_mins * MINUTE_IN_SECONDS));
            $order->update_meta_data('_voodoo_vdo_status_nonce', $status_nonce);
            $order->update_meta_data('_voodoo_vdo_chain_id', VOODOO_VDO_PG_CHAIN_ID);
            $order->save();

            $order->update_status('on-hold', sprintf(
                /* translators: 1: VDO amount */
                __('Awaiting %1$s VDO payment on PulseChain.', 'voodoo-token-payment-gateway'),
                Voodoo_Price::format_amount($vdo_amount)
            ));

            Voodoo_Logger::info('VDO order awaiting payment', array(
                'order_id' => $order_id,
                'amount'   => $vdo_amount,
                'wallet'   => $wallet,
            ));

            return array(
                'result'   => 'success',
                'redirect' => $this->get_return_url($order),
            );
        } catch (Throwable $e) {
            Voodoo_Logger::error('VDO process_payment crashed', array(
                'order_id' => $order_id,
                'message'  => $e->getMessage(),
            ));
            return $this->payment_failure(
                __('Could not start VDO payment. Please try again or contact support.', 'voodoo-token-payment-gateway')
            );
        }
    }

    protected function payment_failure($message) {
        wc_add_notice($message, 'error');
        return array(
            'result'   => 'failure',
            'redirect' => '',
        );
    }

    public function render_payment_instructions($order_id) {
        static $rendered = array();

        if (!$this->should_show_payment_screen()) {
            return;
        }

        $order_id = absint($order_id);
        if (!$order_id || isset($rendered[$order_id])) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() !== $this->id) {
            return;
        }

        $rendered[$order_id] = true;

        if (!$order) {
            return;
        }

        wp_enqueue_style(
            'voodoo-vdo-payment-status',
            VOODOO_VDO_PG_URL . 'assets/css/payment-status.css',
            array(),
            voodoo_vdo_pg_asset_version('assets/css/payment-status.css')
        );

        if (($order->is_paid() || $order->has_status(array('processing', 'completed'))) && $this->order_has_vdo_payment_data($order)) {
            $summary = class_exists('Voodoo_Chain') ? Voodoo_Chain::get_payment_summary($order) : array();
            echo '<div class="voodoo-vdo-paid-box">';
            echo '<p class="voodoo-vdo-paid">' . esc_html__('VDO payment received — your order is now being processed.', 'voodoo-token-payment-gateway') . '</p>';
            if (!empty($summary['received_vdo'])) {
                echo '<p><strong>' . esc_html__('Paid:', 'voodoo-token-payment-gateway') . '</strong> ';
                echo esc_html(Voodoo_Price::format_amount($summary['received_vdo'])) . ' VDO</p>';
            }
            if (!empty($summary['rate']) && !empty($summary['currency'])) {
                echo '<p><strong>' . esc_html__('Rate at order time:', 'voodoo-token-payment-gateway') . '</strong> ';
                echo esc_html(Voodoo_Price::format_rate($summary['rate'], $summary['currency'])) . '</p>';
            }
            if (!empty($summary['tx_hash'])) {
                echo '<p class="voodoo-vdo-tx-ref"><strong>' . esc_html__('Transaction:', 'voodoo-token-payment-gateway') . '</strong> ';
                echo '<code>' . esc_html($summary['tx_hash']) . '</code></p>';
                if (!empty($summary['explorer_url'])) {
                    echo '<p><a href="' . esc_url($summary['explorer_url']) . '" target="_blank" rel="noopener noreferrer">';
                    echo esc_html__('View on PulseChain Scan', 'voodoo-token-payment-gateway') . '</a></p>';
                }
            }
            echo '</div>';
            return;
        }

        $expires = (int) $order->get_meta('_voodoo_vdo_expires_at', true);
        if ($expires && time() > $expires) {
            if (!$order->has_status('cancelled')) {
                $order->update_status('cancelled', __('[VDO] Payment window expired.', 'voodoo-token-payment-gateway'));
            }
            echo '<p class="voodoo-vdo-failed">' . esc_html__('Payment window expired. Please place a new order.', 'voodoo-token-payment-gateway') . '</p>';
            return;
        }

        if ($order->has_status('cancelled')) {
            echo '<p class="voodoo-vdo-failed">' . esc_html__('Payment window expired. Please place a new order.', 'voodoo-token-payment-gateway') . '</p>';
            return;
        }

        $quote = $this->get_stored_quote($order);
        if (!$quote) {
            Voodoo_Logger::error('Missing locked VDO quote on thank-you page', array('order_id' => $order_id));
            echo '<p class="voodoo-vdo-failed">' . esc_html__('Payment details are unavailable. Please contact support.', 'voodoo-token-payment-gateway') . '</p>';
            return;
        }

        $amount   = $quote['amount'];
        $rate     = $quote['rate'];
        $currency = $quote['currency'];
        $updated  = $quote['fetched_at'];
        $wallet   = $order->get_meta('_voodoo_vdo_wallet', true);
        $nonce    = $order->get_meta('_voodoo_vdo_status_nonce', true);
        $expires  = (int) $order->get_meta('_voodoo_vdo_expires_at', true);

        if (!$wallet) {
            return;
        }

        if (!$this->is_order_amount_locked($order)) {
            echo '<p class="voodoo-vdo-failed">' . esc_html__(
                'This order does not have a locked VDO amount yet. Please contact support.',
                'voodoo-token-payment-gateway'
            ) . '</p>';
            return;
        }

        $payment_uri = Voodoo_Chain::build_payment_uri($wallet, $amount);
        $qr_url      = 'https://api.qrserver.com/v1/create-qr-code/?size=280x280&data=' . rawurlencode($payment_uri);

        $expires_text = $expires ? $this->format_vdo_datetime( $expires ) : '';

        echo '<div id="voodoo-vdo-payment-wrapper" data-voodoo-live-monitor="1" data-voodoo-order-id="' . esc_attr((string) $order_id) . '">';
        echo '<h2>' . esc_html__('Complete Your VDO Payment', 'voodoo-token-payment-gateway') . '</h2>';
        echo '<p class="voodoo-vdo-network">' . esc_html__('Use PulseChain network and send Voodoo Token (VDO).', 'voodoo-token-payment-gateway') . '</p>';

        echo '<div class="voodoo-vdo-amount-box">';
        echo '<span class="voodoo-vdo-amount-label">' . esc_html__('Send exactly', 'voodoo-token-payment-gateway') . '</span>';
        echo '<strong id="voodoo-vdo-amount-value" class="voodoo-vdo-amount-value">' . esc_html(Voodoo_Price::format_amount($amount)) . ' VDO</strong>';
        echo '<small class="voodoo-vdo-locked-note">' . esc_html__('This amount is locked to your order.', 'voodoo-token-payment-gateway') . '</small>';
        echo '</div>';

        echo '<div class="voodoo-vdo-address-box">';
        echo '<p class="voodoo-vdo-address-heading">' . esc_html__('Send VDO to this wallet address:', 'voodoo-token-payment-gateway') . '</p>';
        echo '<p class="voodoo-vdo-address" id="voodoo-vdo-wallet-address"><code>' . esc_html($wallet) . '</code></p>';
        echo '<button type="button" class="voodoo-vdo-copy-btn" data-copy-target="voodoo-vdo-wallet-address">' . esc_html__('Copy address', 'voodoo-token-payment-gateway') . '</button>';
        echo '</div>';

        echo '<div class="voodoo-vdo-qr"><img src="' . esc_url($qr_url) . '" alt="' . esc_attr__('Scan to pay VDO', 'voodoo-token-payment-gateway') . '" width="280" height="280" /></div>';

        if ($expires_text) {
            echo '<p class="voodoo-vdo-deadline">' . sprintf(
                /* translators: %s: expiry datetime */
                esc_html__('Pay before: %s', 'voodoo-token-payment-gateway'),
                esc_html($expires_text)
            ) . '</p>';
        }

        echo '<div class="voodoo-vdo-order-meta">';
        echo '<p class="voodoo-vdo-fiat-line"><span>' . esc_html__('Order total:', 'voodoo-token-payment-gateway') . '</span> <strong>' . wp_kses_post(wc_price($order->get_total(), array('currency' => $currency))) . '</strong></p>';
        echo '<p class="voodoo-vdo-rate-line"><span>' . esc_html__('Rate at order time:', 'voodoo-token-payment-gateway') . '</span> <strong id="voodoo-vdo-rate-value">' . esc_html(Voodoo_Price::format_rate($rate, $currency)) . '</strong></p>';
        if ($updated) {
            echo '<p class="voodoo-vdo-updated-line"><small id="voodoo-vdo-updated-at">' . esc_html(sprintf(
                /* translators: %s: time */
                __('Price locked: %s', 'voodoo-token-payment-gateway'),
                $this->format_vdo_datetime( $updated, false )
            )) . '</small></p>';
        }
        echo '</div>';

        echo '<div id="voodoo-vdo-status" class="voodoo-vdo-unpaid">' . esc_html__('Waiting for payment…', 'voodoo-token-payment-gateway') . '</div>';
        echo '<p class="voodoo-vdo-refresh-note"><small>' . esc_html__('If you have made a payment and the page does not update automatically, please refresh it.', 'voodoo-token-payment-gateway') . '</small></p>';
        echo '</div>';

        if (function_exists('voodoo_vdo_pg_render_payment_monitor_inline')) {
            voodoo_vdo_pg_render_payment_monitor_inline($order);
        }
    }
}