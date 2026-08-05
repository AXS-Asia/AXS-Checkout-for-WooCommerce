<?php
/**
 * WooCommerce Blocks (block-based checkout) support for AXS Checkout.
 *
 * Registers the AXS gateway as a payment method for the React/Store-API
 * block checkout, so the gateway appears on stores using the default
 * block-based Checkout block (not only the classic shortcode checkout).
 *
 * @since 1.2.0
 */

if (! defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_AXS_Blocks_Support extends AbstractPaymentMethodType
{
    /**
     * Payment method name/id — must match the gateway id.
     *
     * @var string
     */
    protected $name = 'axs_checkout';

    /**
     * The gateway settings.
     *
     * Declared `protected` to match AbstractPaymentMethodType::$settings —
     * a stricter (private) visibility triggers a fatal access-level error.
     *
     * @var array
     */
    protected $settings = array();

    /**
     * Initialize settings from the gateway option.
     */
    public function initialize()
    {
        $this->settings = get_option('woocommerce_axs_checkout_settings', array());
        if (! is_array($this->settings)) {
            $this->settings = array();
        }
    }

    /**
     * Whether the payment method should be available in block checkout.
     *
     * Defer to the gateway's own is_available() so block and classic
     * checkout agree on availability.
     *
     * @return bool
     */
    public function is_active()
    {
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
        if (isset($gateways[$this->name]) && is_callable(array($gateways[$this->name], 'is_available'))) {
            return $gateways[$this->name]->is_available();
        }

        return ! empty($this->settings['enabled']) && 'yes' === $this->settings['enabled'];
    }

    /**
     * Register the front-end script that defines the block payment method.
     *
     * @return string[] Script handles.
     */
    public function get_payment_method_script_handles()
    {
        $handle = 'wc-axs-checkout-blocks';
        $src    = plugins_url('assets/js/blocks.js', dirname(__FILE__));

        // No build step / dependency-extraction file is shipped, so declare the
        // handful of WordPress script deps the block needs explicitly.
        $deps = array('wc-blocks-registry', 'wp-element', 'wp-html-entities', 'wp-i18n');

        wp_register_script(
            $handle,
            $src,
            $deps,
            $this->get_asset_version($src),
            true
        );

        return array($handle);
    }

    /**
     * Data passed to the front-end block (available via getSetting('axs_checkout_data')).
     *
     * @return array
     */
    public function get_payment_method_data()
    {
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
        $gateway  = isset($gateways[$this->name]) ? $gateways[$this->name] : null;

        $title       = $gateway ? $gateway->get_title() : 'AXS Checkout';
        if ('' === trim((string) $title)) {
            $title = 'AXS Checkout';
        }
        $description = $gateway ? $gateway->get_description() : '';
        $testmode    = ! empty($this->settings['testmode']) && 'yes' === $this->settings['testmode'];

        return array(
            'title'       => $title,
            'description' => $description,
            'testmode'    => $testmode,
            'icon'        => plugins_url('assets/images/axs.svg', dirname(__FILE__)),
            'supports'    => $gateway ? array_filter($gateway->supports, array($gateway, 'supports')) : array('products'),
        );
    }

    /**
     * Version string for cache-busting the script, based on file mtime when available.
     *
     * @param string $src
     * @return string
     */
    private function get_asset_version($src)
    {
        $path = plugin_dir_path(dirname(__FILE__)) . 'assets/js/blocks.js';
        if (file_exists($path)) {
            return (string) filemtime($path);
        }

        return '1.2.1';
    }
}
