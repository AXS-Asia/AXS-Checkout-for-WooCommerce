<?php
/**
 * Decides what an AXS Transaction Query result means for a WooCommerce order.
 *
 * Pure logic: no WordPress or WooCommerce calls, so it can be unit-tested with
 * plain PHP (see tests/test-payment-status.php).
 *
 * @package AXS_Checkout_For_WooCommerce
 * @since 1.3.0
 */

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class WC_AXS_Payment_Status
{
    /** Statuses AXS is known to return in a Transaction Query record. */
    const KNOWN_STATUSES = array('SUCCESS', 'DECLINED', 'SENT', 'EXPIRED', 'VOIDED');

    /** Processor response codes accepted on a successful payment ('' = QR schemes). */
    const APPROVED_CODES = array('', '00', '85');

    /**
     * Decide what to do with an order, given AXS's transaction records for it.
     *
     * Only ever answers "complete", "hold" or "none". It never answers "fail" or
     * "cancel": a status check must not take an order backwards.
     *
     * @param array  $records        Decrypted Transaction Query records.
     * @param int    $order_id       The WooCommerce order ID (sent to AXS as merchantRef).
     * @param int    $expected_cents The order total in cents.
     * @param string $currency       The order currency.
     * @param int    $not_before     Unix time; records older than this belong to an earlier order with the same number and are ignored.
     * @return array ['result' => 'complete'|'hold'|'none', 'record' => array|null, 'reason' => string, 'note' => string]
     */
    public static function decide(array $records, $order_id, int $expected_cents, string $currency, int $not_before): array
    {
        // 1) Only records for this order, newest first by AXS's payment time.
        //    A record from before the order existed belongs to an earlier order
        //    with the same number (e.g. a rebuilt or cloned site) and is ignored.
        //    A record whose time can't be read is kept, and holds the order below.
        $mine = array();
        foreach ($records as $record) {
            if (!is_array($record) || !isset($record['merchantRef']) || (string) $record['merchantRef'] !== (string) $order_id) {
                continue;
            }
            $at = self::timestamp($record);
            if ($at !== 0 && $at < $not_before) {
                continue;
            }
            $mine[] = $record;
        }
        usort($mine, function ($a, $b) {
            return self::timestamp($b) <=> self::timestamp($a);
        });

        // 2) Live successful payments. A voided payment's status changes to VOIDED,
        //    so it no longer counts here.
        $successes = array();
        $returned = false;   // money given back on some record
        $unknown = array();  // statuses we don't recognise
        foreach ($mine as $record) {
            $type = strtoupper(trim((string) ($record['transactionType'] ?? '')));
            $status = strtoupper(trim((string) ($record['status'] ?? '')));

            if ($type === 'VOID' || $type === 'REFUND' || $status === 'VOIDED' || $status === 'REFUNDED') {
                $returned = true;
            } elseif (!in_array($status, self::KNOWN_STATUSES, true)) {
                $unknown[] = $status === '' ? '(empty)' : $status;
            }

            if ($type === 'PAY' && $status === 'SUCCESS') {
                $successes[] = $record;
            }
        }

        // 3) Nothing paid.
        if (empty($successes)) {
            return self::result('none', null, 'No successful payment at AXS.', $returned
                ? 'AXS Checkout: AXS shows a payment for this order that was voided or refunded. Order not changed.'
                : '');
        }

        // 4) Check the newest successful payment.
        $record = $successes[0];
        $note = count($successes) > 1
            ? sprintf('AXS shows %d successful payments for this order. Check for a double charge.', count($successes))
            : '';

        if (self::timestamp($record) === 0) {
            return self::result('hold', $record, 'AXS payment time could not be read.', $note);
        }

        $code = trim((string) ($record['responseCode'] ?? ''));
        if (!in_array($code, self::APPROVED_CODES, true)) {
            return self::result('hold', $record, 'unexpected response code ' . $code . '.', $note);
        }

        $axs_currency = strtoupper(trim((string) ($record['currency'] ?? '')));
        if ($axs_currency !== strtoupper($currency)) {
            return self::result('hold', $record, 'currency mismatch (expected ' . strtoupper($currency) . ', AXS shows ' . $axs_currency . ').', $note);
        }

        // AXS reports the amount in dollars as a string, e.g. "10.79".
        $received_cents = (int) round(floatval($record['amount'] ?? 0) * 100);
        if ($received_cents !== $expected_cents) {
            return self::result('hold', $record, sprintf('amount mismatch (expected %s, AXS shows %s).', self::money($expected_cents), self::money($received_cents)), $note);
        }

        if ($returned) {
            return self::result('hold', $record, 'AXS also shows a void or refund for this order.', $note);
        }
        if (!empty($unknown)) {
            return self::result('hold', $record, 'AXS also shows an unrecognised status (' . implode(', ', array_unique($unknown)) . ').', $note);
        }

        return self::result('complete', $record, '', $note);
    }

    /**
     * AXS payment time as a Unix timestamp, or 0 if it can't be read.
     */
    public static function timestamp($record): int
    {
        if (!is_array($record) || empty($record['paymentDateTime']) || !is_string($record['paymentDateTime'])) {
            return 0;
        }
        // ISO 8601 with up to 6 fractional digits, e.g. 2026-12-21T08:35:01.501903Z
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $record['paymentDateTime'])) {
            return 0;
        }
        try {
            return (new \DateTimeImmutable($record['paymentDateTime']))->getTimestamp();
        } catch (\Exception $e) {
            return 0;
        }
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function result(string $result, $record, string $reason, string $note): array
    {
        return array('result' => $result, 'record' => $record, 'reason' => $reason, 'note' => $note);
    }
}
