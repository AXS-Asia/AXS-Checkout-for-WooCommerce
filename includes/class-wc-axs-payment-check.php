<?php
/**
 * Payment status check: asks AXS directly whether an order was paid, as a
 * backup for when AXS's payment notification (webhook) does not reach the site.
 *
 * It runs when the customer returns to the order-received page, just before
 * WooCommerce cancels an unpaid order, on a schedule after checkout, and from
 * the "Check payment with AXS" order action. A check can only complete an
 * order, put it on hold for review, or leave it as it is. It never fails or
 * cancels an order.
 *
 * @package AXS_Checkout_For_WooCommerce
 * @since 1.3.0
 */

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class WC_AXS_Payment_Check
{
    const GATEWAY_ID = 'axs_checkout';
    const ACTION_HOOK = 'axs_checkout_check_payment';
    const ACTION_GROUP = 'axs-checkout';
    const ORDER_ACTION = 'axs_checkout_check_payment';

    /** Seconds after checkout at which scheduled checks run. */
    const SCHEDULE = array(900, 7200, 86400);

    /** A payment may not be older than the order minus this many seconds (clock skew). */
    const CLOCK_SKEW = 600;

    /** Seconds between checks triggered by the order-received page, per order. */
    const RETURN_THROTTLE = 30;

    /** Seconds after which a lock is considered abandoned. */
    const LOCK_STALE = 60;

    /** Cancel runs an order may be kept back for when AXS can't be reached. */
    const MAX_DEFERRALS = 3;

    /** Seconds of AXS calls allowed within one run of WooCommerce's unpaid-order cancel job. */
    const CANCEL_RUN_BUDGET = 20;

    /** Per-run state for WooCommerce's unpaid-order cancel job. */
    private static $run_started = 0;
    private static $run_stopped = '';

    public static function init()
    {
        add_action('template_redirect', array(__CLASS__, 'on_order_received'), 5);
        add_action('woocommerce_cancel_unpaid_orders', array(__CLASS__, 'start_cancel_run'), 1);
        add_filter('woocommerce_cancel_unpaid_order', array(__CLASS__, 'on_cancel_unpaid_order'), 9999, 2);
        add_action(self::ACTION_HOOK, array(__CLASS__, 'on_scheduled_check'), 10, 1);
        add_filter('woocommerce_order_actions', array(__CLASS__, 'add_order_action'), 10, 2);
        add_action('woocommerce_order_action_' . self::ORDER_ACTION, array(__CLASS__, 'on_order_action'));
        add_action('admin_notices', array(__CLASS__, 'admin_notices'));
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'on_status_changed'), 10, 4);
    }

    /* ------------------------------------------------------------------ */
    /* The check                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Ask AXS whether an order was paid, and act on the answer.
     *
     * @param int    $order_id
     * @param string $trigger 'return' | 'cancel' | 'scheduled' | 'admin'
     * @return string completed | held | none | not_completed | error_transient | error_config |
     *                skipped_paid | skipped_ineligible | skipped_locked | skipped_throttle
     */
    public static function check($order_id, $trigger)
    {
        $order = self::fresh_order($order_id);
        if (!$order || $order->get_payment_method() !== self::GATEWAY_ID) {
            return 'skipped_ineligible';
        }
        if ($order->is_paid()) {
            return 'skipped_paid';
        }
        if (!self::is_eligible($order, $trigger)) {
            return 'skipped_ineligible';
        }

        if ($trigger === 'return') {
            // A transient, not order meta: saving the order would change its
            // modified date and postpone WooCommerce's unpaid-order cancel.
            $key = 'axs_checkout_lookup_' . $order->get_id();
            if (get_transient($key)) {
                return 'skipped_throttle';
            }
            set_transient($key, 1, self::RETURN_THROTTLE);
        }

        $gateway = self::gateway();
        $settings = $gateway ? $gateway->get_query_settings() : null;
        if (!$settings) {
            self::record_error('config', 'AXS Checkout settings are incomplete (payment link, client ID or secret).');
            return 'error_config';
        }

        // Call AXS outside the lock: the lock is held only while the order is changed.
        $generator = new PaymentLinkGenerator();
        $response = $generator->queryTransactions(
            $settings['host'],
            $settings['link_id'],
            $settings['client_id'],
            $settings['secret'],
            (string) $order->get_id()
        );

        if (empty($response['ok'])) {
            $kind = $response['kind'] === 'transient' ? 'transient' : 'config';
            self::log('payment-check-error', array(
                'order_id' => $order->get_id(),
                'trigger' => $trigger,
                'kind' => $kind,
                'error' => $response['error'],
            ));
            self::record_error($kind, $response['error']);
            return 'error_' . $kind;
        }
        self::clear_error();

        $created = $order->get_date_created();
        $not_before = ($created ? $created->getTimestamp() : time()) - self::CLOCK_SKEW;
        $decision = WC_AXS_Payment_Status::decide(
            $response['records'],
            $order->get_id(),
            (int) round((float) $order->get_total() * 100),
            (string) $order->get_currency(),
            $not_before
        );

        self::log('payment-check', array(
            'order_id' => $order->get_id(),
            'trigger' => $trigger,
            'records' => count($response['records']),
            'result' => $decision['result'],
        ));

        if ($decision['result'] === 'none') {
            self::add_note_once($order, $decision['note']);
            return 'none';
        }

        if (!self::lock($order->get_id())) {
            return 'skipped_locked';
        }

        try {
            // Re-read under the lock: AXS's notification may have arrived meanwhile.
            $order = self::fresh_order($order->get_id());
            if (!$order) {
                return 'skipped_ineligible';
            }
            if ($order->is_paid()) {
                return 'skipped_paid';
            }
            if (!self::is_eligible($order, $trigger)) {
                return 'skipped_ineligible';
            }

            $record = $decision['record'];

            if ($decision['result'] === 'hold') {
                $order->update_status('on-hold', 'AXS Checkout: a payment was found at AXS but the order is held for review: ' . $decision['reason']);
                self::add_note_once($order, $decision['note']);
                self::unschedule($order->get_id());
                return 'held';
            }

            if (!self::complete_payment($order, $record, 'lookup')) {
                $order = self::fresh_order($order_id);
                if ($order) {
                    $order->add_order_note('AXS Checkout: AXS shows this order as paid, but WooCommerce did not mark it paid (another plugin may have stopped it). Please check the order.');
                }
                return 'not_completed';
            }
            $order->add_order_note(sprintf(
                'AXS Checkout payment confirmed with AXS (payment status check). Amount: %s %s. Transaction ID: %s',
                $record['amount'] ?? 'N/A',
                $record['currency'] ?? 'N/A',
                ($record['transactionRef'] ?? '') !== '' ? $record['transactionRef'] : 'N/A'
            ));
            self::add_note_once($order, $decision['note']);
            delete_transient('axs_checkout_notice_cache');
            return 'completed';
        } finally {
            self::unlock($order_id);
        }
    }

    /**
     * Whether a check may change this order, for the given trigger.
     */
    public static function is_eligible(WC_Order $order, $trigger)
    {
        $status = $order->get_status();

        if ($trigger === 'admin') {
            // Only statuses WooCommerce can mark paid (pending, on-hold, failed, cancelled).
            return in_array($status, array('pending', 'on-hold', 'failed', 'cancelled'), true);
        }

        if (in_array($status, array('pending', 'failed'), true)) {
            return true;
        }

        // A customer may pay after WooCommerce's time limit has cancelled the order.
        // Only orders cancelled that way are revived, never ones a person cancelled.
        if ($status === 'cancelled') {
            return $order->get_meta('_cancelled_by_unpaid_timeout') === 'yes'
                || $order->get_meta('_axs_timeout_cancel') === 'yes';
        }

        return false;
    }

    /**
     * Mark an order paid from an AXS transaction record. Caller holds the lock.
     *
     * Shared by the payment notification (webhook) and the payment status check.
     *
     * @param WC_Order $order
     * @param array    $record AXS transaction fields (transactionRef, paymentScheme, paymentDateTime)
     * @param string   $source 'notification' | 'lookup'
     * @return bool Whether the order is now paid.
     */
    public static function complete_payment(WC_Order $order, array $record, $source)
    {
        $transaction_ref = isset($record['transactionRef']) ? (string) $record['transactionRef'] : '';
        if ($transaction_ref !== '') {
            $order->update_meta_data('_axs_transaction_ref', $transaction_ref);
        }

        // Void/refund availability depends on the scheme (AXS has no void/refund for QR).
        $payment_scheme = isset($record['paymentScheme']) ? strtoupper(trim((string) $record['paymentScheme'])) : '';
        if ($payment_scheme !== '') {
            $order->update_meta_data('_axs_payment_scheme', $payment_scheme);
        }

        $order->update_meta_data('_axs_confirmed_by', $source);

        // Void vs Refund depends on the payment day, so use AXS's payment time,
        // not the time of the check.
        if ($source === 'lookup' && !$order->get_date_paid('edit')) {
            $paid_at = WC_AXS_Payment_Status::timestamp($record);
            if ($paid_at > 0) {
                $order->set_date_paid($paid_at);
            }
        }

        // payment_complete() saves these changes together with the new status. If it
        // refuses (status not payable) or a hook throws, nothing above is saved.
        $order->payment_complete($transaction_ref);

        $check = self::fresh_order($order->get_id());
        if (!$check || !$check->is_paid()) {
            self::log('payment-complete-failed', array('order_id' => $order->get_id(), 'source' => $source));
            return false;
        }

        self::unschedule($order->get_id());
        return true;
    }

    /**
     * When an order leaves "cancelled", forget that it was cancelled by the time
     * limit, so a later cancel by a person is never treated as one.
     */
    public static function on_status_changed($order_id, $from, $to, $order = null)
    {
        if ($from !== 'cancelled' || $to === 'cancelled') {
            return;
        }
        if (!$order instanceof WC_Order) {
            $order = wc_get_order($order_id);
        }
        if ($order && $order->get_meta('_axs_timeout_cancel') !== '') {
            $order->delete_meta_data('_axs_timeout_cancel');
            $order->save_meta_data();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Triggers                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Customer is back on the order-received page.
     */
    public static function on_order_received()
    {
        if (!function_exists('is_order_received_page') || !is_order_received_page()) {
            return;
        }

        $order_id = absint(get_query_var('order-received'));
        $key = isset($_GET['key']) ? wc_clean(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!$order_id || $key === '') {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order || !hash_equals((string) $order->get_order_key(), (string) $key)) {
            return;
        }
        if ($order->get_payment_method() !== self::GATEWAY_ID || $order->is_paid() || !self::is_eligible($order, 'return')) {
            return;
        }

        // Checked moments ago (e.g. a page refresh): nothing to do, don't wait.
        if (get_transient('axs_checkout_lookup_' . $order_id)) {
            return;
        }

        // AXS's notification usually lands within a couple of seconds of the
        // redirect. Give it a moment so a healthy site doesn't need to ask AXS.
        sleep(2);
        $order = self::fresh_order($order_id);
        if (!$order || $order->is_paid()) {
            return;
        }

        self::check($order_id, 'return');
    }

    /**
     * Start of a run of WooCommerce's unpaid-order cancel job.
     */
    public static function start_cancel_run()
    {
        self::$run_started = 0;
        self::$run_stopped = '';
    }

    /**
     * Just before WooCommerce cancels an unpaid order: ask AXS first.
     *
     * @param bool     $should_cancel
     * @param WC_Order $order
     * @return bool
     */
    public static function on_cancel_unpaid_order($should_cancel, $order = null)
    {
        if (!$should_cancel || !($order instanceof WC_Order) || $order->get_payment_method() !== self::GATEWAY_ID) {
            return $should_cancel;
        }

        // Keep the cancel job fast: stop asking AXS after the first error or after
        // the time budget. Orders left over are kept back for the next run, but
        // each one counts the run, so none is kept back more than MAX_DEFERRALS runs.
        if (self::$run_stopped === 'config') {
            // Settings problem: retrying won't help. Cancel as WooCommerce intended.
            $order->update_meta_data('_axs_timeout_cancel', 'yes');
            return true;
        }
        if (self::$run_stopped !== '' || (self::$run_started && time() - self::$run_started > self::CANCEL_RUN_BUDGET)) {
            return self::defer_or_cancel($order);
        }
        if (!self::$run_started) {
            self::$run_started = time();
        }

        $result = self::check($order->get_id(), 'cancel');

        switch ($result) {
            case 'none':
            case 'skipped_ineligible':
                // Cancel as WooCommerce intended, marked so a late payment can still revive it.
                $order->update_meta_data('_axs_timeout_cancel', 'yes');
                return true;

            case 'error_transient':
                self::$run_stopped = 'transient';
                return self::defer_or_cancel($order);

            case 'error_config':
                self::$run_stopped = 'config';
                $order->update_meta_data('_axs_timeout_cancel', 'yes');
                return true;

            default:
                // completed, held, skipped_paid, skipped_locked: not to be cancelled now.
                return false;
        }
    }

    /**
     * Keep an order back from this cancel run, unless it has already been kept
     * back MAX_DEFERRALS times; then let WooCommerce cancel it as usual.
     *
     * @param WC_Order $order
     * @return bool Whether WooCommerce should cancel it now.
     */
    private static function defer_or_cancel(WC_Order $order)
    {
        $key = 'axs_checkout_defer_' . $order->get_id();
        $deferred = (int) get_transient($key);
        if ($deferred >= self::MAX_DEFERRALS) {
            delete_transient($key);
            $order->update_meta_data('_axs_timeout_cancel', 'yes');
            return true;
        }
        set_transient($key, $deferred + 1, DAY_IN_SECONDS);
        return false;
    }

    /**
     * Scheduled check after checkout.
     *
     * @param int $order_id
     */
    public static function on_scheduled_check($order_id)
    {
        $result = self::check(absint($order_id), 'scheduled');
        if (in_array($result, array('completed', 'held', 'skipped_paid'), true)) {
            self::unschedule(absint($order_id));
        }
    }

    /**
     * Schedule checks after checkout. Called on every checkout attempt for the
     * order, so a retry pushes the checks back rather than adding more.
     *
     * @param int $order_id
     */
    public static function schedule($order_id)
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        self::unschedule($order_id);
        foreach (self::SCHEDULE as $delay) {
            as_schedule_single_action(time() + $delay, self::ACTION_HOOK, array((int) $order_id), self::ACTION_GROUP);
        }
    }

    public static function unschedule($order_id)
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::ACTION_HOOK, array((int) $order_id), self::ACTION_GROUP);
        }
    }

    /**
     * "Check payment with AXS" in the order screen's actions list.
     */
    public static function add_order_action($actions, $order = null)
    {
        if (!$order instanceof WC_Order) {
            global $theorder;
            $order = $theorder;
        }
        if ($order instanceof WC_Order && $order->get_payment_method() === self::GATEWAY_ID && !$order->is_paid()
            && self::is_eligible($order, 'admin') && current_user_can('manage_woocommerce')) {
            $actions[self::ORDER_ACTION] = 'Check payment with AXS';
        }
        return $actions;
    }

    /**
     * @param WC_Order $order
     */
    public static function on_order_action($order)
    {
        if (!current_user_can('manage_woocommerce') || !$order instanceof WC_Order) {
            return;
        }

        $result = self::check($order->get_id(), 'admin');

        $messages = array(
            'none' => 'AXS Checkout: checked with AXS. No successful payment found for this order. AXS may no longer return payments that are more than about a day old, so for an older order check the AXS merchant portal before treating it as unpaid.',
            'error_transient' => 'AXS Checkout: could not reach AXS to check this payment. Please try again later.',
            'error_config' => 'AXS Checkout: the payment check failed. Check the AXS Checkout settings (payment link, client ID and secret) and the log (WooCommerce > Status > Logs, source axs-checkout).',
            'skipped_paid' => 'AXS Checkout: this order is already marked paid.',
            'skipped_locked' => 'AXS Checkout: this order is being updated right now. Please try again in a minute.',
            'skipped_ineligible' => 'AXS Checkout: this order cannot be checked in its current status.',
        );
        if (isset($messages[$result])) {
            $fresh = self::fresh_order($order->get_id());
            if ($fresh) {
                $fresh->add_order_note($messages[$result]);
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* Admin notices                                                       */
    /* ------------------------------------------------------------------ */

    public static function admin_notices()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $error = get_option('axs_checkout_check_error');
        if (is_array($error) && ($error['kind'] ?? '') === 'config' && time() - (int) ($error['time'] ?? 0) < DAY_IN_SECONDS) {
            printf(
                '<div class="notice notice-error"><p><strong>AXS Checkout:</strong> %s %s</p></div>',
                esc_html('the payment status check with AXS is failing:'),
                esc_html((string) ($error['message'] ?? ''))
            );
        }

        $missed = self::count_missed_notifications();
        if ($missed >= 2) {
            printf(
                '<div class="notice notice-warning"><p><strong>AXS Checkout:</strong> %s</p></div>',
                esc_html(sprintf(
                    "AXS's payment notifications aren't reaching this site. %d of the last 10 AXS payments were confirmed by checking with AXS instead. Ask your web host to check that its firewall (for example Mod_Security) allows requests to /wc-api/axs_checkout.",
                    $missed
                ))
            );
        }
    }

    /**
     * Of the last 10 AXS orders paid more than 20 minutes ago (and after the
     * last notification that did get through), how many were confirmed by a
     * status check and never received AXS's notification.
     *
     * Counting only payments after the last notification that arrived means
     * the warning clears as soon as the host fixes the block.
     */
    private static function count_missed_notifications()
    {
        $cached = get_transient('axs_checkout_notice_cache');
        if ($cached !== false) {
            return (int) $cached;
        }

        $since = (int) get_option('axs_checkout_last_notification', 0);
        $until = time() - 20 * MINUTE_IN_SECONDS;
        if ($since >= $until) {
            set_transient('axs_checkout_notice_cache', 0, HOUR_IN_SECONDS);
            return 0;
        }

        $orders = wc_get_orders(array(
            'payment_method' => self::GATEWAY_ID,
            'date_paid' => ($since + 1) . '...' . $until,
            'orderby' => 'date',
            'order' => 'DESC',
            'limit' => 10,
            'type' => 'shop_order',
        ));

        $missed = 0;
        foreach ($orders as $order) {
            if ($order->get_meta('_axs_confirmed_by') === 'lookup' && $order->get_meta('_axs_notified') !== 'yes') {
                $missed++;
            }
        }

        set_transient('axs_checkout_notice_cache', $missed, HOUR_IN_SECONDS);
        return $missed;
    }

    /* ------------------------------------------------------------------ */
    /* Lock                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Record that an AXS notification reached the site (clears the warning).
     */
    public static function notification_received()
    {
        update_option('axs_checkout_last_notification', time(), false);
        delete_transient('axs_checkout_notice_cache');
    }

    /** Lock values held by this request, by order ID. */
    private static $held_locks = array();

    /**
     * Take the per-order lock. Atomic: relies on the options table's unique key.
     * (add_option() is not atomic: it upserts.) The value is "<time>-<token>",
     * so only the holder can release it.
     */
    public static function lock($order_id)
    {
        global $wpdb;
        $order_id = (int) $order_id;
        $name = 'axs_checkout_lock_' . $order_id;
        $now = time();
        $value = $now . '-' . wp_generate_password(12, false);

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            $value
        ));

        if ($inserted !== 1) {
            // Take over a lock left behind by a request that died.
            $inserted = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '-', 1) AS UNSIGNED) < %d",
                $value,
                $name,
                $now - self::LOCK_STALE
            ));
        }

        if ($inserted === 1) {
            self::$held_locks[$order_id] = $value;
            return true;
        }
        return false;
    }

    /**
     * Wait up to $seconds for the lock.
     */
    public static function lock_wait($order_id, $seconds)
    {
        $deadline = microtime(true) + $seconds;
        do {
            if (self::lock($order_id)) {
                return true;
            }
            usleep(250000);
        } while (microtime(true) < $deadline);
        return false;
    }

    /**
     * Release the lock, only if this request still holds it.
     */
    public static function unlock($order_id)
    {
        global $wpdb;
        $order_id = (int) $order_id;
        if (!isset(self::$held_locks[$order_id])) {
            return;
        }
        $wpdb->delete($wpdb->options, array(
            'option_name' => 'axs_checkout_lock_' . $order_id,
            'option_value' => self::$held_locks[$order_id],
        ));
        unset(self::$held_locks[$order_id]);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Load the order from the database, not from this request's cache.
     */
    public static function fresh_order($order_id)
    {
        $order_id = absint($order_id);
        if (!$order_id) {
            return false;
        }
        if (function_exists('wc_get_container') && class_exists('Automattic\WooCommerce\Caches\OrderCache')) {
            try {
                wc_get_container()->get('Automattic\WooCommerce\Caches\OrderCache')->remove($order_id);
            } catch (\Throwable $e) {
                // Cache not available: fall through to a normal load.
            }
        }
        // HPOS data caching (an optional WooCommerce setting) keeps order rows in
        // its own cache group; the data store clears them.
        try {
            $store = WC_Data_Store::load('order');
            $store->clear_cached_data(array($order_id));
        } catch (\Throwable $e) {
            // Older WooCommerce or posts storage: no such cache.
        }
        clean_post_cache($order_id);
        return wc_get_order($order_id);
    }

    private static function gateway()
    {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return null;
        }
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways[self::GATEWAY_ID]) ? $gateways[self::GATEWAY_ID] : null;
    }

    private static function add_note_once(WC_Order $order, $note)
    {
        if ($note === '') {
            return;
        }
        $hash = md5($note);
        if ($order->get_meta('_axs_check_note') === $hash) {
            return;
        }
        $order->update_meta_data('_axs_check_note', $hash);
        $order->save();
        $order->add_order_note($note);
    }

    private static function record_error($kind, $message)
    {
        update_option('axs_checkout_check_error', array(
            'kind' => $kind,
            'message' => (string) $message,
            'time' => time(),
        ), false);
    }

    private static function clear_error()
    {
        if (get_option('axs_checkout_check_error') !== false) {
            delete_option('axs_checkout_check_error');
        }
    }

    private static function log($label, array $data)
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info($label . ': ' . wp_json_encode($data), array('source' => 'axs-checkout'));
        }
    }
}
