<?php
if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Voodoo_VDO_Blocks_Integration extends AbstractPaymentMethodType {

    protected $gateway;

    public function __construct($gateway = null) {
        $this->name    = 'voodoo-vdo';
        $this->gateway = $gateway;
    }

    public function initialize() {}

    public function is_active() {
        return $this->gateway && method_exists($this->gateway, 'is_available') && $this->gateway->is_available();
    }

    public function get_payment_method_script_handles() {
        if (function_exists('voodoo_vdo_pg_register_block_script')) {
            voodoo_vdo_pg_register_block_script();
        }
        return array('voodoo-vdo-block-support');
    }

    public function get_payment_method_data() {
        return array(
            'id'          => $this->name,
            'title'       => $this->gateway ? $this->gateway->get_title() : '',
            'description' => $this->gateway ? $this->gateway->get_description() : '',
            'icon_url'    => $this->gateway && method_exists($this->gateway, 'get_icon_url') ? $this->gateway->get_icon_url() : '',
            'supports'    => array('products'),
        );
    }
}