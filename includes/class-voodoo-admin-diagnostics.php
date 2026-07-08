<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_Admin_Diagnostics {

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'register_menu'), 99);
        add_action('admin_init', array(__CLASS__, 'handle_actions'));
        // Version notice removed per user request
    }

    public static function register_menu() {
        add_submenu_page(
            'woocommerce',
            __('VDO Diagnostics', 'voodoo-token-payment-gateway'),
            __('VDO Diagnostics', 'voodoo-token-payment-gateway'),
            'manage_woocommerce',
            'voodoo-vdo-diagnostics',
            array(__CLASS__, 'render_page')
        );
    }

    public static function inject_version_notice($settings, $current_section) {
        if ('voodoo-vdo' !== $current_section) {
            return $settings;
        }

        array_unshift(
            $settings,
            array(
                'title' => sprintf(
                    /* translators: %s: plugin version */
                    __('Voodoo VDO plugin version: %s', 'voodoo-token-payment-gateway'),
                    VOODOO_VDO_PG_RELEASE
                ),
                'type'  => 'title',
                'desc'  => sprintf(
                    '<a href="%s">%s</a>',
                    esc_url(admin_url('admin.php?page=voodoo-vdo-diagnostics')),
                    esc_html__('Open VDO diagnostics & payment recheck', 'voodoo-token-payment-gateway')
                ),
                'id'    => 'voodoo_vdo_version_title',
            )
        );

        return $settings;
    }

    public static function handle_actions() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $page = $_GET['page'] ?? '';
        if (empty($page) || 'voodoo-vdo-diagnostics' !== $page) {
            return;
        }

        $voodoo_action = $_GET['voodoo_action'] ?? '';
        $nonce = $_GET['_wpnonce'] ?? '';
        if (empty($voodoo_action) || empty($nonce)) {
            return;
        }

        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($nonce)), 'voodoo_vdo_diag_action')) {
            wp_die(esc_html__('Security check failed.', 'voodoo-token-payment-gateway'));
        }

        $action   = sanitize_key(wp_unslash($voodoo_action));
        $order_id = !empty( $_GET['order_id'] ?? '' ) ? absint( wp_unslash( $_GET['order_id'] ?? '' ) ) : 0;

        if ('verify_order' === $action && $order_id && class_exists('Voodoo_Chain')) {
            $order  = wc_get_order($order_id);
            $result = false;

            if ($order && voodoo_vdo_pg_is_plugin_order($order) && function_exists('voodoo_vdo_pg_with_order_write_context')) {
                $result = (bool) voodoo_vdo_pg_with_order_write_context(function () use ($order) {
                    if (Voodoo_Chain::verify_single_order($order)) {
                        return true;
                    }
                    return Voodoo_Chain::force_complete_verified_order($order);
                });
            }

            $fresh = wc_get_order($order_id);
            if ($fresh && $fresh->has_status(array('processing', 'completed'))) {
                $result = true;
            }

            /* translators: %d: order ID */
            $notice = $result
                ? sprintf(__('Order #%d verified and moved to processing.', 'voodoo-token-payment-gateway'), $order_id)
                : sprintf(__('Order #%d: payment match found but WooCommerce status could not be updated. Check PHP error logs.', 'voodoo-token-payment-gateway'), $order_id);
            set_transient('voodoo_vdo_diag_notice_' . get_current_user_id(), $notice, 30);
        }

        wp_safe_redirect(admin_url('admin.php?page=voodoo-vdo-diagnostics&order_id=' . $order_id));
        exit;
    }

    public static function render_page() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $order_id = !empty( $_GET['order_id'] ?? '' ) ? absint( wp_unslash( $_GET['order_id'] ?? '' ) ) : 135;
        $notice   = get_transient('voodoo_vdo_diag_notice_' . get_current_user_id());
        if ($notice) {
            delete_transient('voodoo_vdo_diag_notice_' . get_current_user_id());
        }

        $report = class_exists('Voodoo_Chain') ? Voodoo_Chain::diagnose_order($order_id) : array('error' => 'Voodoo_Chain not loaded');
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('VDO Payment Diagnostics', 'voodoo-token-payment-gateway'); ?></h1>

            <?php if ($notice) : ?>
                <div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <p>
                <strong><?php esc_html_e('Main plugin file:', 'voodoo-token-payment-gateway'); ?></strong>
                <code><?php echo esc_html(VOODOO_VDO_PG_PATH . 'voodoo-token-payment-gateway.php'); ?></code>
            </p>

            <form method="get" action="">
                <input type="hidden" name="page" value="voodoo-vdo-diagnostics" />
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="order_id"><?php esc_html_e('Order ID', 'voodoo-token-payment-gateway'); ?></label></th>
                        <td>
                            <input type="number" name="order_id" id="order_id" value="<?php echo esc_attr((string) $order_id); ?>" min="1" />
                            <button type="submit" class="button"><?php esc_html_e('Diagnose', 'voodoo-token-payment-gateway'); ?></button>
                            <?php if ($order_id) : ?>
                                <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=voodoo-vdo-diagnostics&voodoo_action=verify_order&order_id=' . $order_id), 'voodoo_vdo_diag_action')); ?>">
                                    <?php esc_html_e('Force recheck & complete order', 'voodoo-token-payment-gateway'); ?>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </form>

            <h2><?php esc_html_e('Diagnostic report', 'voodoo-token-payment-gateway'); ?></h2>
            <pre style="background:#fff;border:1px solid #ccd0d4;padding:16px;max-width:100%;overflow:auto;"><?php echo esc_html(wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></pre>

            <h2><?php esc_html_e('If the plugin does not update correctly after upload', 'voodoo-token-payment-gateway'); ?></h2>
            <ol>
                <li><?php esc_html_e('Delete the entire folder wp-content/plugins/voodoo-token-payment-gateway/ on the server.', 'voodoo-token-payment-gateway'); ?></li>
                <li><?php esc_html_e('Upload the fresh plugin folder again.', 'voodoo-token-payment-gateway'); ?></li>
                <li><?php esc_html_e('In WordPress → Plugins, deactivate then activate the plugin.', 'voodoo-token-payment-gateway'); ?></li>
                <li><?php esc_html_e('If your host uses OPcache, purge PHP/cache (or restart PHP).', 'voodoo-token-payment-gateway'); ?></li>
            </ol>
        </div>
        <?php
    }
}