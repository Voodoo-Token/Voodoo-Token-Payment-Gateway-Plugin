<?php
/**
 * Uninstall Voodoo Token Payment Gateway.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

wp_clear_scheduled_hook('voodoo_vdo_check_pending_payments');