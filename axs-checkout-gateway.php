<?php
/*
 * Plugin Name: AXS Checkout for WooCommerce​
 * Plugin URI: https://axs.com.sg/business/axs-checkout/
 * Description: Accepts cards and QR payments using AXS Checkout. Supports local and foreign payment schemes.​
 * Author: AXS Pte Ltd​
 * Author URI: https://axs.com.sg/business/axs-checkout/
 * Developer: AXS Pte Ltd​
 * Developer URI: https://axs.com.sg/business/axs-checkout/
 * Version: 1.3.0
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.4
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 */

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Include the PaymentLinkGenerator class
require_once plugin_dir_path(__FILE__) . 'payment_link_generator.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-wc-axs-payment-status.php';

/**
 * WooCommerce fallback notice.
 *
 * @since 1.0.0
 */
function woocommerce_extension_template_missing_wc_notice()
{
    /* translators: %s WC download URL link. */
    echo '<div class="error"><p><strong>' . sprintf(esc_html__('WooCommerce AXS Checkout Payment Gateway requires WooCommerce to be installed and active. You can download %s here.', 'woocommerce-extension-template'), '<a href="https://woocommerce.com/" target="_blank">WooCommerce</a>') . '</strong></p></div>';
}

/*
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 *
 * The gateway reads and writes orders only through WooCommerce's order CRUD
 * (wc_get_order(), $order->update_meta_data(), $order->save()), which works
 * against both the legacy post tables and the HPOS custom order tables. Without
 * this declaration WooCommerce lists the plugin as incompatible on HPOS stores
 * and can block merchants from enabling the feature.
 *
 * @since 1.2.5
 */
add_action('before_woocommerce_init', 'axs_checkout_declare_hpos_compatibility');
function axs_checkout_declare_hpos_compatibility()
{
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
}

/*
 * This action hook registers our PHP class as a WooCommerce payment gateway
 */
add_filter('woocommerce_payment_gateways', 'axs_checkout_add_gateway_class');
function axs_checkout_add_gateway_class($gateways)
{
    $gateways[] = 'WC_AXS_Checkout_Gateway'; // your class name is here
    return $gateways;
}

/*
 * Register support for the WooCommerce Blocks (block-based) checkout, so the
 * gateway also appears on stores using the default Checkout block — not only
 * the classic shortcode checkout.
 *
 * @since 1.2.0
 */
add_action('woocommerce_blocks_loaded', 'axs_checkout_register_blocks_support');
function axs_checkout_register_blocks_support()
{
    if (! class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) {
        return;
    }

    require_once plugin_dir_path(__FILE__) . 'includes/class-wc-axs-blocks-support.php';

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function ($payment_method_registry) {
            $payment_method_registry->register(new WC_AXS_Blocks_Support());
        }
    );
}

/*
 * The class itself, please note that it is inside plugins_loaded action hook
 */
add_action('plugins_loaded', 'axs_checkout_init_gateway_class');

/**
 * Returns the class instance when plugins are
 * loaded.
 *
 * @since 1.0.0
 */
function axs_checkout_init_gateway_class()
{

    if (! class_exists('WooCommerce')) {
        add_action('admin_notices', 'woocommerce_extension_template_missing_wc_notice');
        return;
    }

    class WC_AXS_Checkout_Gateway extends WC_Payment_Gateway
    {

        /**
         * Whether the gateway is running in test (sandbox) mode.
         *
         * Declared explicitly to avoid PHP 8.2 "dynamic property" deprecation
         * notices (which become fatal errors in PHP 9.0).
         *
         * @var bool
         */
        protected $testmode = false;

        /**
         * Class constructor
         *
         * @since 1.0.0
         */
        public function __construct()
        {

            $this->id = 'axs_checkout'; // payment gateway plugin ID
            $this->icon = plugin_dir_url(__FILE__) . 'assets/images/axs.svg'; // URL of the icon that will be displayed on checkout page near your gateway name
            $this->has_fields = true; // in case you need a custom credit card form
            $this->method_title = 'AXS Checkout for WooCommerce​';
            $this->method_description = 'Enables seamless and secure payments for credit/debit cards, QR (local and foreign wallets), Apple Pay and more.'; // will be displayed on the options page

            $this->supports = array(
                'products',
                'refunds',
            );

            // Method with all the options fields
            $this->init_form_fields();

            // Load the settings.
            $this->init_settings();
            $this->title = "";
            $this->description = $this->get_option('description');
            $this->enabled = $this->get_option('enabled');
            $this->testmode = 'yes' === $this->get_option('testmode');

            // This action hook saves the settings
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

            // custom JavaScript to obtain a token
            // add_action('wp_enqueue_scripts', array($this, 'payment_scripts'));

            // You can also register a webhook here
            add_action('woocommerce_api_axs_checkout', array($this, 'webhook'));

            // Show whether a reversal will be a Void (same-day, SGT) or Refund
            // on the order admin screen, so the merchant knows before clicking.
            // Rendered as a hidden template here; admin JS moves it into the
            // refund panel, under the amount/reason fields.
            add_action('woocommerce_admin_order_data_after_order_details', array($this, 'render_refund_operation_notice'));
            add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_refund_notice'));
        }

        /**
         * On the order admin screen, show whether a full reversal right now
         * would be a Void (same calendar day in SGT) or a Refund (after that).
         *
         * The notice is rendered here as a HIDDEN template. The refund fields
         * ("Refund amount" / "Reason for refund") live inside WooCommerce's
         * refund panel, which is injected/toggled by WooCommerce's own JS and
         * has no server-side hook to render into. Admin JS
         * (admin-refund-notice.js) moves this notice into that panel, under the
         * input fields, when the merchant opens it.
         *
         * @param WC_Order $order
         * @since 1.2.0
         */
        public function render_refund_operation_notice($order)
        {
            if (! $order instanceof WC_Order) {
                return;
            }

            // Only relevant for orders paid through this gateway that have an AXS ref.
            if ($order->get_payment_method() !== $this->id || ! $order->get_meta('_axs_transaction_ref')) {
                return;
            }

            // Only meaningful while the order is in a reversible/paid state.
            if (! in_array($order->get_status(), array('processing', 'completed', 'on-hold'), true)) {
                return;
            }

            if ($this->is_qr_payment($order)) {
                $msg = '<strong>Not available</strong> — AXS does not support void/refund for QR payments ('
                    . esc_html($order->get_meta('_axs_payment_scheme'))
                    . '). Use "Refund manually" to record the refund and reimburse the customer outside AXS.';
            } else {
                $op = $this->get_refund_operation_label($order);
                $msg = ('Void' === $op)
                    ? '<strong>Void</strong> (same-day, Singapore time). Full refunds processed on the same day (Singapore Time, SGT) will be treated as void transactions. Partial refunds can only be processed from the following day onwards.'
                    : '<strong>Refund</strong> (after same-day, Singapore time). Both full and partial refunds are supported for up to 180 days from the transaction date (Singapore Time, SGT).';
            }

            // Hidden template — admin JS clones this into the refund panel.
            echo '<div id="axs-refund-op-notice-template" style="display:none;">'
                . '<p class="form-field form-field-wide axs-refund-op-notice" style="margin-top:10px;padding:8px;background:#f0f6fc;border-left:3px solid #2271b1;">'
                . wp_kses_post($msg)
                . '</p>'
                . '</div>';
        }

        /**
         * Enqueue the admin JS that moves the reversal notice into the refund
         * panel. Only on the WooCommerce order edit screen (classic + HPOS).
         *
         * @param string $hook Current admin page hook suffix.
         * @since 1.2.2
         */
        public function enqueue_admin_refund_notice($hook)
        {
            // Classic post-based order edit: post.php / post-new.php with the
            // shop_order post type. HPOS: the WooCommerce "wc-orders" page.
            $is_classic_order = in_array($hook, array('post.php', 'post-new.php'), true)
                && isset($_GET['post'])
                && 'shop_order' === get_post_type((int) wp_unslash($_GET['post']));
            $is_hpos_order = false !== strpos((string) $hook, 'wc-orders');

            if (! $is_classic_order && ! $is_hpos_order) {
                return;
            }

            // Cache-bust on file mtime (same convention as the blocks script),
            // falling back to the plugin version.
            $path    = plugin_dir_path(__FILE__) . 'assets/js/admin-refund-notice.js';
            $version = file_exists($path) ? (string) filemtime($path) : '1.2.2';

            wp_enqueue_script(
                'axs-admin-refund-notice',
                plugin_dir_url(__FILE__) . 'assets/js/admin-refund-notice.js',
                array('jquery'),
                $version,
                true
            );
        }
        
        /**
         * Plugin options
         *
         * @since 1.0.0
         */
        public function init_form_fields()
        {
            $this->form_fields = array(
                'enabled' => array(
                    'title'       => 'Enable/Disable',
                    'label'       => 'Enable AXS Checkout for WooCommerce​',
                    'type'        => 'checkbox',
                    'description' => '',
                    'default'     => 'no'
                ),
                'testmode' => array(
                    'title'       => 'Test mode',
                    'label'       => 'Enable Test Mode',
                    'type'        => 'checkbox',
                    'description' => 'Enable test mode to process transactions using test API keys.',
                    'default'     => 'no',
                    'desc_tip'    => true,
                ),
                'test_merchant_link' => array(
                    'title'       => 'Test Payment Link',
                    'description' => '',
                    'type'        => 'text',
                ),
                'test_client_key' => array(
                    'title'       => 'Test Client ID',
                    'description' => '',
                    'type'        => 'text'
                ),
                'test_Secret_key' => array(
                    'title'       => 'Test Secret',
                    'description' => '',
                    'type'        => 'password'
                ),
                'merchant_link' => array(
                    'title'       => 'Live Payment Link',
                    'description' => '',
                    'type'        => 'text',
                ),
                'client_key' => array(
                    'title'       => 'Live Client ID',
                    'description' => '',
                    'type'        => 'text'
                ),
                'Secret_key' => array(
                    'title'       => 'Live Secret',
                    'description' => '',
                    'type'        => 'password'
                ),
            );
        }

        /**
         * Show content inside the payment fields page
         *
         * @since 1.0.0
         */
        public function payment_fields()
        {
            if ($this->enabled !== 'yes') {
                echo '<div class="woocommerce-error">AXS Checkout is currently unavailable. Please try again later.</div>';
                return;
            }

            // Display the payment gateway description
            echo wpautop(wp_kses_post('Secure and seamless online payments'));

            // Display test mode notice if in test mode
            if ($this->testmode) {
                echo '<div class="woocommerce-info">AXS Checkout is currently in test mode. You can use test credentials to make test payments.</div>';
            }
        }

        /**
         * Fields validation
         *
         * @since 1.0.0
         */
        public function validate_fields()
        {
            // Check if we're in test mode
            $is_test_mode = 'yes' === $this->get_option('testmode');

            // Get the appropriate keys based on test mode
            $merchant_link = $is_test_mode ? $this->get_option('test_merchant_link') : $this->get_option('merchant_link');
            $client_key = $is_test_mode ? $this->get_option('test_client_key') : $this->get_option('client_key');
            $secret_key = $is_test_mode ? $this->get_option('test_Secret_key') : $this->get_option('Secret_key');

            // Validate merchant link
            if (empty($merchant_link)) {
                wc_add_notice('Sandbox/Production Merchant link is not set up! Please set up in the payment option page.', 'error');
                return false;
            }

            // Validate client key
            if (empty($client_key)) {
                wc_add_notice('Sandbox/Production Client key is not set up! Please set up in the payment option page.', 'error');
                return false;
            }

            // Validate secret key
            if (empty($secret_key)) {
                wc_add_notice('Sandbox/Production Secret key is not set up! Please set up in the payment option page.', 'error');
                return false;
            }

            return true;
        }

        /**
         * Log data.
         *
         * Writes through WooCommerce's own logger (WC_Logger) so entries land in
         * `wp-content/uploads/wc-logs/`, which WooCommerce protects from public access
         * (deny rules plus a hash suffix in the filename) and which merchants can read
         * under WooCommerce → Status → Logs.
         *
         * Earlier versions wrote plain .txt files to `wp-content/axs-logs/`. That directory
         * has no access protection, so on most servers the log files were readable by anyone
         * who requested their URL. Logs can contain payment details, so they must never be
         * written somewhere web-accessible.
         *
         * If WC_Logger is unavailable for any reason, fall back to the legacy directory —
         * but harden it first (index.php + .htaccess) so the files are not exposed.
         *
         * @param string $prefix Identifies the kind of event (used as the log entry prefix).
         * @param mixed  $data   The data to log.
         * @param string $suffix Optional extra identifier appended to the prefix.
         * @return void
         *
         * @since 1.2.5 Logs now go to WooCommerce's protected log directory.
         */
        private function log_data($prefix, $data, $suffix = '')
        {
            $label = $prefix . (!empty($suffix) ? '-' . $suffix : '');
            $message = $label . ': ' . print_r($data, true);

            if (function_exists('wc_get_logger')) {
                $logger = wc_get_logger();
                if ($logger) {
                    $logger->debug($message, array('source' => 'axs-checkout'));
                    return;
                }
            }

            // Fallback: legacy directory, hardened against public access.
            $log_dir = WP_CONTENT_DIR . '/axs-logs';
            if (!file_exists($log_dir)) {
                mkdir($log_dir, 0755, true);
            }
            $this->protect_log_dir($log_dir);

            $filename = $prefix . '-' . date('Y-m-d-H-i-s');
            if (!empty($suffix)) {
                $filename .= '-' . $suffix;
            }

            file_put_contents($log_dir . '/' . $filename . '.txt', print_r($data, true));
        }

        /**
         * Drop guard files into a log directory so its contents cannot be fetched over HTTP.
         *
         * `index.php` stops directory listings everywhere; `.htaccess` blocks direct file
         * access on Apache. nginx ignores `.htaccess`, so on nginx the definitive protection
         * is that logs go to WooCommerce's own log directory instead (see log_data()).
         *
         * @param string $log_dir Absolute path to the directory to protect.
         * @return void
         *
         * @since 1.2.5
         */
        private function protect_log_dir($log_dir)
        {
            if (!is_dir($log_dir)) {
                return;
            }

            if (!file_exists($log_dir . '/index.php')) {
                file_put_contents($log_dir . '/index.php', "<?php\n// Silence is golden.\n");
            }

            if (!file_exists($log_dir . '/.htaccess')) {
                file_put_contents($log_dir . '/.htaccess', "Order deny,allow\nDeny from all\n");
            }
        }

        /**
         * Processing the payments here
         *
         * @since 1.0.0
         */
        public function process_payment($order_id)
        {
            // we need it to get any order detailes
            $order = wc_get_order($order_id);

            if (! $order) {
                wc_add_notice('Order not found. Please try again.', 'error');
                return array(
                    'result' => 'fail'
                );
            }

            // Get the appropriate keys based on test mode
            $is_test_mode = 'yes' === $this->get_option('testmode');
            $merchant_link = $is_test_mode ? $this->get_option('test_merchant_link') : $this->get_option('merchant_link');
            $client_key = $is_test_mode ? $this->get_option('test_client_key') : $this->get_option('client_key');
            $secret_key = $is_test_mode ? $this->get_option('test_Secret_key') : $this->get_option('Secret_key');

            // Initialize PaymentLinkGenerator
            $generator = new PaymentLinkGenerator();


            // Prepare payment parameters
            $params = [
                'clientId' => $client_key,
                // Convert to cents. Round the scaled value rather than casting it:
                // a bare (int) cast truncates, and floats like 2.01 * 100 evaluate to
                // 200.99999999999997, which would be sent as 200 instead of 201.
                'amount' => (int) round( (float) $order->get_total() * 100 ),
                'currency' => $order->get_currency(),
                'merchantRef' => $order->get_id(),
                'successUrl' => $order->get_checkout_order_received_url(),
                // Send failed payments back to the order-pay page so the customer can
                // immediately retry, rather than to the order-received (thank-you) page.
                'failUrl' => $order->get_checkout_payment_url(),
                'webhookUrl' => home_url('/wc-api/axs_checkout'),
                'expiry' => 300 // 5 minutes expiry
            ];


            // Generate payment link
            try {
                $payment_link = $generator->generatePaymentLink($merchant_link, $client_key, $secret_key, $params);
            } catch (\Throwable $exception) {
                $this->log_data('payment-link-error', array(
                    'order_id' => $order_id,
                    'error' => $exception->getMessage(),
                ));
                wc_add_notice('Payment initialization failed. Please try again.', 'error');
                return array(
                    'result' => 'fail'
                );
            }

            if (empty($payment_link)) {
                $this->log_data('payment-link-error', array(
                    'order_id' => $order_id,
                    'error' => 'Empty payment link returned by generator.',
                ));
                wc_add_notice('Payment initialization failed. Please try again.', 'error');
                return array(
                    'result' => 'fail'
                );
            }

            // Store payment link in order meta for reference
            $order->update_meta_data('_axs_payment_link', $payment_link);
            // Ensure order shows a readable payment method title in details/emails
            $order->set_payment_method_title('AXS Checkout');
            $order->save();

            // Backup for a lost AXS payment notification: check with AXS later
            // if the order is still unpaid (see WC_AXS_Payment_Check).
            if (class_exists('WC_AXS_Payment_Check')) {
                WC_AXS_Payment_Check::schedule($order->get_id());
            }

            // Log order data using the new function
            // NOTE: do not log $params — it contains the client ID.

            // Return success and redirect to payment link
            return array(
                'result' => 'success',
                'redirect' => $payment_link
            );
        }

        /**
         * Resolve the AXS API host used for Void/Refund, based on test/live mode.
         *
         * These are AXS's fixed endpoints and differ from the merchant Payment Link
         * host. Overridable via the `axs_checkout_api_host` filter.
         *
         * @return string Base host, no trailing slash.
         */
        protected function get_api_host()
        {
            $host = $this->testmode
                ? 'https://merchant.uat.pay.axs.com.sg'
                : 'https://merchant.axsasia.com';

            return apply_filters('axs_checkout_api_host', $host, $this->testmode);
        }

        /**
         * Settings for AXS's Transaction Query API, used by the payment status check.
         *
         * The merchantLinkId is the last path segment of the configured Payment
         * Link, e.g. https://checkout.svc.uat.pay.axs.com.sg/hpp/checkout/LTS5DKOUGQ
         * gives LTS5DKOUGQ. The host is overridable via `axs_checkout_query_host`.
         *
         * @return array|null ['host', 'link_id', 'client_id', 'secret'], or null if incomplete.
         * @since 1.3.0
         */
        public function get_query_settings()
        {
            $link = trim((string) ($this->testmode ? $this->get_option('test_merchant_link') : $this->get_option('merchant_link')));
            $client_id = (string) ($this->testmode ? $this->get_option('test_client_key') : $this->get_option('client_key'));
            $secret = (string) ($this->testmode ? $this->get_option('test_Secret_key') : $this->get_option('Secret_key'));

            $path = (string) parse_url($link, PHP_URL_PATH);
            $segments = array_values(array_filter(explode('/', $path), 'strlen'));
            $link_id = $segments ? (string) end($segments) : '';

            if ($link_id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $link_id) || $client_id === '' || $secret === '') {
                return null;
            }

            $host = $this->testmode
                ? 'https://member.uat.pay.axs.com.sg'
                : 'https://payment.axsasia.com';

            return array(
                'host' => apply_filters('axs_checkout_query_host', $host, $this->testmode),
                'link_id' => $link_id,
                'client_id' => $client_id,
                'secret' => $secret,
            );
        }

        /**
         * Whether the order was paid on the same calendar day as today, in
         * Singapore time (Asia/Singapore).
         *
         * AXS's Void eligibility is judged in SGT — a payment at 11pm SGT is
         * still "today" in SGT but "yesterday" in UTC, so we must NOT use the
         * store's WP timezone or UTC here.
         *
         * @param WC_Order $order
         * @return bool
         */
        protected function is_same_day_sgt($order)
        {
            $sgt       = new DateTimeZone('Asia/Singapore');
            $paid_date = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
            if (! $paid_date) {
                return false;
            }

            $paid_day = $paid_date->setTimezone($sgt)->format('Y-m-d');
            $today    = (new DateTime('now', $sgt))->format('Y-m-d');

            return $paid_day === $today;
        }

        /**
         * Whether the order was paid with a QR scheme (PayNow, Alipay+, WeChat Pay).
         *
         * AXS does not support Void or Refund for QR payments — reversals for
         * these must be handled outside AXS. Detection uses the paymentScheme
         * reported by the AXS webhook (stored as `_axs_payment_scheme`).
         *
         * The scheme values match AXS's documented webhook enum (VISA /
         * MASTERCARD / PAYNOW / ALIPAY / WECHATPAY); PAYNOW is also verified
         * from a real UAT webhook. Adjustable via the `axs_checkout_qr_schemes`
         * filter. Orders paid before this meta existed return false here and
         * fall through to AXS's own API rejection.
         *
         * @param WC_Order $order
         * @return bool
         * @since 1.2.1
         */
        protected function is_qr_payment($order)
        {
            $scheme = strtoupper((string) $order->get_meta('_axs_payment_scheme'));
            if ('' === $scheme) {
                return false;
            }

            $qr_schemes = apply_filters('axs_checkout_qr_schemes', array(
                'PAYNOW',
                'ALIPAY',
                'WECHATPAY',
            ));

            return in_array($scheme, array_map('strtoupper', (array) $qr_schemes), true);
        }

        /**
         * Hide the "Refund via AXS Checkout" button for QR-paid orders, since
         * AXS cannot process a void/refund for them. WooCommerce's "Refund
         * manually" button remains available for bookkeeping; the merchant
         * reimburses the customer outside AXS.
         *
         * @param WC_Order $order
         * @return bool
         * @since 1.2.1
         */
        public function can_refund_order($order)
        {
            if ($order && $this->is_qr_payment($order)) {
                return false;
            }

            return parent::can_refund_order($order);
        }

        /**
         * The AXS operation that a FULL reversal of this order would use right now:
         * "Void" if same-day (SGT), otherwise "Refund".
         *
         * Used to label the action in the admin so the merchant sees clearly
         * whether clicking refund will Void or Refund. (Partial amounts are
         * always Refund, but the order-level indicator reflects the full-reversal
         * case, which is what "same-day" governs.)
         *
         * @param WC_Order $order
         * @return string 'Void' or 'Refund'
         */
        public function get_refund_operation_label($order)
        {
            return $this->is_same_day_sgt($order) ? 'Void' : 'Refund';
        }

        /**
         * Process a refund from the WooCommerce order screen.
         *
         * Chooses Void vs Refund automatically:
         *  - Same calendar day (SGT) AND full amount  -> Void
         *  - Otherwise (later day, or partial amount) -> Refund
         *
         * @param int        $order_id
         * @param float|null $amount
         * @param string     $reason
         * @return bool|WP_Error  true on success, WP_Error on failure.
         *
         * @since 1.2.0
         */
        public function process_refund($order_id, $amount = null, $reason = '')
        {
            $order = wc_get_order($order_id);
            if (!$order) {
                return new WP_Error('axs_refund_error', 'Order not found.');
            }

            $original_transaction_ref = $order->get_meta('_axs_transaction_ref');
            if (empty($original_transaction_ref)) {
                return new WP_Error('axs_refund_error', 'No AXS transaction reference found for this order; cannot refund.');
            }

            // AXS does not support Void/Refund for QR payments at all. Reject
            // locally with a clear message instead of a cryptic AXS API error.
            if ($this->is_qr_payment($order)) {
                return new WP_Error('axs_refund_error', 'AXS does not support void/refund for QR payments (e.g. PayNow, Alipay+, WeChat Pay). Use "Refund manually" to record the refund, and reimburse the customer outside AXS.');
            }

            if ($amount === null || $amount <= 0) {
                return new WP_Error('axs_refund_error', 'Refund amount must be greater than zero.');
            }

            // Credentials for the active mode.
            $is_test_mode = 'yes' === $this->get_option('testmode');
            $client_key = $is_test_mode ? $this->get_option('test_client_key') : $this->get_option('client_key');
            $secret_key = $is_test_mode ? $this->get_option('test_Secret_key') : $this->get_option('Secret_key');

            if (empty($client_key) || empty($secret_key)) {
                return new WP_Error('axs_refund_error', 'AXS credentials are not configured.');
            }

            $order_total   = (float) $order->get_total();
            $amount        = (float) $amount;
            $is_full       = (int) round($amount * 100) >= (int) round($order_total * 100);
            $is_same_day   = $this->is_same_day_sgt($order);

            // On the payment day (SGT) the only reversal AXS offers is a Void,
            // and Void is full-amount only — the Refund API rejects same-day
            // transactions. Reject a same-day partial locally, before any API
            // call, with a message that explains what to do instead.
            if ($is_same_day && ! $is_full) {
                return new WP_Error('axs_refund_error', 'Partial refunds are unavailable on the day of payment (Singapore Time, SGT). Same-day transactions can only be voided in full. Please retry the partial refund from the following day onwards.');
            }

            // Void applies only to a same-day (SGT) FULL reversal; otherwise Refund.
            $use_void = ($is_same_day && $is_full);

            $generator = new PaymentLinkGenerator();
            $api_host  = $this->get_api_host();

            if ($use_void) {
                $params = array('originalTransactionRef' => $original_transaction_ref);
                $result = $generator->voidOrRefund($api_host, 'void', $client_key, $secret_key, $params);
                $op_label = 'Void';
            } else {
                // refundAmount is a STRING in CENTS.
                $params = array(
                    'originalTransactionRef' => $original_transaction_ref,
                    'refundAmount'           => (string) ((int) round($amount * 100)),
                );
                $result = $generator->voidOrRefund($api_host, 'refund', $client_key, $secret_key, $params);
                $op_label = 'Refund';
            }

            if (empty($result['success'])) {
                $message = !empty($result['reason'])
                    ? $result['reason']
                    : (!empty($result['error']) ? $result['error'] : 'Unknown error.');
                $this->log_data('refund-error', array(
                    'order_id'  => $order_id,
                    'operation' => $op_label,
                    'amount'    => $amount,
                    'result'    => $result,
                ));
                $order->add_order_note(sprintf('AXS Checkout %s failed: %s', $op_label, $message));
                return new WP_Error('axs_refund_error', sprintf('AXS %s failed: %s', $op_label, $message));
            }

            $order->add_order_note(sprintf(
                'AXS Checkout %s successful. Amount: %s. AXS %s ref: %s. Reason: %s',
                $op_label,
                wc_price($amount),
                $op_label,
                $result['transactionRef'] !== '' ? $result['transactionRef'] : 'N/A',
                $reason !== '' ? $reason : 'N/A'
            ));

            return true;
        }

        /**
         * Webhook
         *
         * @since 1.0.0
         */
        public function webhook()
        {
            $raw_input = file_get_contents('php://input');

            // Prepare webhook request data for logging
            $request_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]";
            $webhook_data = [
                'request_method' => $_SERVER['REQUEST_METHOD'] ?? 'N/A',
                'request_url' => $request_url,
                'content_type' => $_SERVER['CONTENT_TYPE'] ?? 'N/A',
                'get_data' => $_GET ?? [],
                'post_data' => $_POST ?? [],
                'raw_input' => $raw_input
            ];

            // Log webhook request data using the new function
            // NOTE: do not log $webhook_data — it contains the raw JWE token.

            // Initialize PaymentLinkGenerator
            $generator = new PaymentLinkGenerator();

            // Get the appropriate secret key based on test mode
            $is_test_mode = 'yes' === $this->get_option('testmode');
            $secret_key = $is_test_mode ? $this->get_option('test_Secret_key') : $this->get_option('Secret_key');

            // Extract the token from common webhook formats before falling back to the URL query.
            $jweToken = null;

            if (isset($_REQUEST['data']) && is_string($_REQUEST['data'])) {
                $jweToken = wp_unslash($_REQUEST['data']);
            }

            if (! $jweToken && ! empty($raw_input)) {
                $decoded_body = json_decode($raw_input, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded_body) && isset($decoded_body['data']) && is_string($decoded_body['data'])) {
                    $jweToken = $decoded_body['data'];
                }
            }

            if (! $jweToken && ! empty($raw_input)) {
                $body_params = array();
                parse_str($raw_input, $body_params);
                if (isset($body_params['data']) && is_string($body_params['data'])) {
                    $jweToken = $body_params['data'];
                }
            }

            if (! $jweToken) {
                $jweToken = $generator->extractJWEFromPaymentLink($request_url);
            }

            // NOTE: never log $secret_key (it is the JWE shared key) or the decrypted
            // payload — both would write payment credentials/details to disk.

            if ($jweToken) {
                // Now decrypt the extracted JWE token
                try {
                    $decrypted_data = $generator->decryptJWE($jweToken, $secret_key);
                } catch (\Throwable $exception) {
                    $this->log_data('webhook-error', array(
                        'error' => 'Decryption threw an exception',
                        'details' => $exception->getMessage(),
                    ));
                    status_header(500);
                    exit('Decryption exception');
                }

                // NOTE: do not log $decrypted_data — it holds the full payment payload.
                // To debug a webhook, log only the specific non-sensitive fields needed
                // (e.g. merchantRef and status).

                if ($decrypted_data['success']) {
                    // Verify the webhook data
                    if (!isset($decrypted_data['payload']['merchantRef'])) {
                        status_header(400);
                        exit('Invalid webhook data');
                    }

                    // Get the order
                    $order = wc_get_order($decrypted_data['payload']['merchantRef']);
                    if (!$order) {
                        $this->log_data('webhook-missing-order', array(
                            'merchantRef' => $decrypted_data['payload']['merchantRef'],
                        ));
                        status_header(200);
                        exit('Order not found - acknowledged');
                    }

                    // A notification from AXS got through: the merchant warning about
                    // missed notifications is recalculated.
                    WC_AXS_Payment_Check::notification_received();

                    // Verify the payment status
                    if (isset($decrypted_data['payload']['status'])) {
                        switch ($decrypted_data['payload']['status']) {
                            case 'SUCCESS':
                                // Defence in depth: never mark an order paid on status alone.
                                // Confirm the processor response code, then that the amount and
                                // currency AXS reports actually match this order before completing.
                                $payload = $decrypted_data['payload'];

                                // 0) Idempotency: if the order is already paid, don't process
                                //    this SUCCESS again (AXS may retry webhook delivery).
                                if ($order->is_paid()) {
                                    $order->update_meta_data('_axs_notified', 'yes');
                                    $order->save();
                                    $order->add_order_note('AXS Checkout payment notification received; order already marked paid, no change.');
                                    break;
                                }

                                // 1) Processor response code must not indicate a failure.
                                //    Card schemes send ISO 8583 codes: "00" = approved, "85" =
                                //    approved for a zero-value amount. QR schemes (e.g. PayNow)
                                //    send an EMPTY responseCode on success, so an empty/missing
                                //    code is acceptable. A non-empty code outside the approved
                                //    set is an anomaly: hold the order for manual review — AXS
                                //    still reported SUCCESS, so never mark it failed here.
                                $response_code = isset($payload['responseCode']) ? trim((string) $payload['responseCode']) : '';
                                if ($response_code !== '' && !in_array($response_code, array('00', '85'), true)) {
                                    $this->log_data('webhook-rejected', array(
                                        'reason' => 'Unexpected responseCode on SUCCESS status',
                                        'responseCode' => $response_code,
                                        'merchantRef' => $payload['merchantRef'] ?? '',
                                    ));
                                    $order->update_status('on-hold', 'AXS Checkout reported SUCCESS but with unexpected response code ' . $response_code . ' — order held for manual review.');
                                    break;
                                }

                                // 2) Currency must match the order.
                                $axs_currency = isset($payload['currency']) ? strtoupper((string) $payload['currency']) : '';
                                if ($axs_currency !== strtoupper($order->get_currency())) {
                                    $this->log_data('webhook-rejected', array(
                                        'reason' => 'Currency mismatch',
                                        'expected' => $order->get_currency(),
                                        'received' => $axs_currency,
                                        'merchantRef' => $payload['merchantRef'] ?? '',
                                    ));
                                    $order->update_status('on-hold', 'AXS Checkout payment held: currency mismatch (expected ' . $order->get_currency() . ', received ' . $axs_currency . ').');
                                    break;
                                }

                                // 3) Amount must match the order. AXS sends the webhook amount as a
                                //    decimal-dollar STRING (e.g. "10.79") — NOT cents. Compare in
                                //    integer cents to avoid float-precision issues.
                                $received_cents = (int) round(floatval($payload['amount'] ?? 0) * 100);
                                $expected_cents = (int) round(floatval($order->get_total()) * 100);
                                if ($received_cents !== $expected_cents) {
                                    $this->log_data('webhook-rejected', array(
                                        'reason' => 'Amount mismatch',
                                        'expected_cents' => $expected_cents,
                                        'received_cents' => $received_cents,
                                        'raw_received' => $payload['amount'] ?? null,
                                        'merchantRef' => $payload['merchantRef'] ?? '',
                                    ));
                                    $order->update_status('on-hold', sprintf(
                                        'AXS Checkout payment held: amount mismatch (expected %s, received %s).',
                                        wc_price($expected_cents / 100),
                                        wc_price($received_cents / 100)
                                    ));
                                    break;
                                }

                                // All checks passed — complete the payment, under the per-order
                                // lock shared with the payment status check, so the two can never
                                // both complete the same order.
                                $order_id = $order->get_id();
                                if (!WC_AXS_Payment_Check::lock_wait($order_id, 5)) {
                                    // Busy: ask AXS to send this notification again.
                                    status_header(503);
                                    exit('Order busy, retry');
                                }
                                $order = WC_AXS_Payment_Check::fresh_order($order_id);
                                if (!$order) {
                                    WC_AXS_Payment_Check::unlock($order_id);
                                    status_header(200);
                                    exit('Order not found - acknowledged');
                                }
                                $order->update_meta_data('_axs_notified', 'yes');
                                if ($order->is_paid()) {
                                    $order->save();
                                    $order->add_order_note('AXS Checkout payment notification received; order already marked paid, no change.');
                                    WC_AXS_Payment_Check::unlock($order_id);
                                    break;
                                }
                                $transaction_ref = $payload['transactionRef'] ?? '';
                                // Saves the AXS transaction ref (for refunds/voids) and the payment
                                // scheme (AXS has no void/refund for QR schemes), then completes.
                                try {
                                    $completed = WC_AXS_Payment_Check::complete_payment($order, $payload, 'notification');
                                } finally {
                                    WC_AXS_Payment_Check::unlock($order_id);
                                }
                                if (!$completed) {
                                    $order->add_order_note('AXS Checkout: AXS reported this payment as successful, but WooCommerce did not mark the order paid (another plugin may have stopped it). Please check the order.');
                                    break;
                                }
                                $order->add_order_note(sprintf(
                                    'AXS Checkout payment completed successfully. Amount: %s %s. Transaction ID: %s',
                                    $payload['amount'] ?? 'N/A',
                                    $payload['currency'] ?? 'N/A',
                                    $transaction_ref !== '' ? $transaction_ref : 'N/A'
                                ));
                                break;
                            case 'DECLINED':
                                // Idempotency: a DECLINED arriving after the order was paid
                                // (out-of-order or duplicate delivery) must never flip a paid
                                // order back to failed.
                                if ($order->is_paid()) {
                                    $order->add_order_note('AXS Checkout sent DECLINED for an order already marked paid — ignored (out-of-order or duplicate webhook).');
                                    break;
                                }
                                // Under the same lock as completion, so a decline for an earlier
                                // attempt can't overwrite a payment confirmed a moment ago.
                                $order_id = $order->get_id();
                                if (!WC_AXS_Payment_Check::lock_wait($order_id, 5)) {
                                    status_header(503);
                                    exit('Order busy, retry');
                                }
                                try {
                                    $order = WC_AXS_Payment_Check::fresh_order($order_id);
                                    if (!$order || $order->is_paid()) {
                                        if ($order) {
                                            $order->add_order_note('AXS Checkout sent DECLINED for an order already marked paid — ignored (out-of-order or duplicate webhook).');
                                        }
                                        break;
                                    }
                                    // Payment failed
                                    $order->update_meta_data('_axs_notified', 'yes');
                                    $order->update_status('failed', 'AXS Checkout payment failed.');
                                } finally {
                                    WC_AXS_Payment_Check::unlock($order_id);
                                }
                                $order->add_order_note(sprintf(
                                    'AXS Checkout payment failed. Amount: %s %s. Transaction ID: %s',
                                    $decrypted_data['payload']['amount'] ?? 'N/A',
                                    $decrypted_data['payload']['currency'] ?? 'N/A',
                                    $decrypted_data['payload']['transactionRef'] ?? 'N/A'
                                ));
                                break;
                            case 'EXPIRED':
                                // The payment attempt expired without completing. Leave the order
                                // in its current (pending) state so the customer can retry — do NOT
                                // cancel or fail it (an expiry is not a definitive failure). We only
                                // add a note for merchant visibility. This mirrors how modern
                                // gateways (e.g. Stripe) treat an expired checkout session.
                                $order->add_order_note(sprintf(
                                    'AXS Checkout payment attempt expired before completion; order left pending for retry. Amount: %s %s. Transaction ID: %s',
                                    $decrypted_data['payload']['amount'] ?? 'N/A',
                                    $decrypted_data['payload']['currency'] ?? 'N/A',
                                    $decrypted_data['payload']['transactionRef'] ?? 'N/A'
                                ));
                                break;
                            default:
                                // Unknown status
                                $order->add_order_note('AXS Checkout payment status: ' . $decrypted_data['payload']['status']);
                                break;
                        }

                        // Just return success response for webhook
                        status_header(200);
                        exit('Webhook processed successfully');
                    }

                    status_header(400);
                    exit('Missing payment status');
                } else {
                    // Log decryption error
                    $this->log_data('webhook-error', array(
                        'error' => 'Decryption failed',
                        'details' => $decrypted_data,
                    ));
                    status_header(500);
                    exit('Decryption failed');
                }
            } else {
                // Log extraction error
                $this->log_data('webhook-error', ['error' => 'Could not extract JWE token from payment link']);
                status_header(400);
                exit('Missing JWE token');
            }
        }
    }

    // Payment status check (backup for AXS payment notifications). Registered
    // here, after the gateway class exists, because it needs WooCommerce.
    require_once plugin_dir_path(__FILE__) . 'includes/class-wc-axs-payment-check.php';
    WC_AXS_Payment_Check::init();
}
