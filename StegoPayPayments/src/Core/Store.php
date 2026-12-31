<?php
/**
 * Everything the module needs from the shop platform, behind one interface so the logic can be tested
 * without it.
 */

namespace StegoPay\Shopware\Core;

interface Store
{
    // In Shopware the "order" is the order transaction being paid (an order gets a new one when the buyer switches
    // payment method); ids are 32-character hex strings.

    /**
     * ['id', 'key' (order key), 'total' (decimal string), 'currency', 'needs_payment' (bool), 'paid' (bool: already
     * paid or being fulfilled), 'status' (a name for notes), optional 'number' (the order number customers see)] or null.
     */
    public function order(string $id): ?array;

    /** US dollars per one unit of $currency, as a decimal string, or null when no rate can be had right now. */
    public function usdRate(string $currency): ?string;

    /** The newest payment this plugin made for the order: ['payment_id', 'amount_usd', 'amount', 'currency', 'created_at'] or null. */
    public function lastPayment(string $orderId): ?array;

    public function savePayment(string $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void;

    /** Atomically mark a payment as handled. True only for the one caller that gets to record it. */
    public function claim(string $paymentId): bool;

    /** Undo claim() when recording failed, so a retried webhook can try again. */
    public function unclaim(string $paymentId): void;

    /** Mark the order paid with the payment id as the transaction id. */
    public function complete(string $orderId, string $paymentId, string $note): void;

    /** Put the order on hold for the merchant to look at, with a note saying why. */
    public function hold(string $orderId, string $note): void;

    /** A private order note. */
    public function note(string $orderId, string $note): void;

    /** The shop's own log. */
    public function log(string $level, string $message, array $context = []): void;
}
