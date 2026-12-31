<?php declare(strict_types=1);

namespace StegoPay\Shopware;

use Shopware\Core\System\StateMachine\Transition;
use StegoPay\Shopware\Core\Money;
use StegoPay\Shopware\Core\Store;

/**
 * The Store interface on top of Shopware 6.7. The "order" the shared logic pays is an order transaction (Shopware
 * gives an order a new one when the buyer switches payment method). Reads use plain SQL on Shopware's tables;
 * every change goes through Shopware itself: the state machine for "paid" (so flows, mails and the state history
 * work as for any other method) and the repositories for tags and custom fields.
 *
 * Notes for the merchant go to the order's "Crypto payment" custom field (admin: order > Details > Custom fields)
 * and, for the paid transition, to the payment state history. Orders that need a look get the tag
 * "Crypto payment: check needed".
 */
final class ShopwareStore implements Store
{
    public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425';
    public const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily
    public const RATE_TTL = 3600;
    public const STORE_KEY = 'StegoPayPayments.internal.storeKey';
    public const REVIEW_TAG_ID = '5d1f0c3e8a7b4e6f9c2d1a0b3e4f5a6b';
    public const REVIEW_TAG_NAME = 'Crypto payment: check needed';
    public const NOTES_FIELD = 'stegopay_notes';
    public const PAYMENT_FIELD = 'stegopay_payment_id';
    /** transaction states that can still take this payment (each has a "paid" transition) */
    public const PAYABLE = ['open', 'in_progress', 'reminded', 'failed'];
    /** transaction states that mean money for the order was already taken */
    public const PAID = ['paid', 'paid_partially', 'authorized', 'refunded', 'refunded_partially', 'chargeback'];
    private const MAX_NOTES = 20000;

    /** @var object Doctrine\DBAL\Connection (fetchAssociative, fetchOne, executeStatement) */
    private $db;
    /** @var object Shopware\Core\System\StateMachine\StateMachineRegistry (transition) */
    private $states;
    /** @var object order.repository (update) */
    private $orders;
    /** @var object order_transaction.repository (update) */
    private $transactions;
    /** @var object Shopware\Core\System\SystemConfig\SystemConfigService (getString, set) */
    private $config;
    /** @var object Psr\Log\LoggerInterface */
    private $logger;
    /** @var object Shopware\Core\Framework\Context */
    private $context;
    /** @var callable fn(string $url): ?string */
    private $http;
    /** @var callable fn(): int */
    private $clock;

    public function __construct($db, $states, $orders, $transactions, $config, $logger, $context, ?callable $http = null, ?callable $clock = null)
    {
        $this->db = $db;
        $this->states = $states;
        $this->orders = $orders;
        $this->transactions = $transactions;
        $this->config = $config;
        $this->logger = $logger;
        $this->context = $context;
        $this->http = $http ?: [self::class, 'httpGet'];
        $this->clock = $clock ?: 'time';
    }

    /** The plugin's tables (MySQL), created by its migration. */
    public static function schema(): array
    {
        $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            'CREATE TABLE IF NOT EXISTS `stegopay_payment` (
                `id` INTEGER PRIMARY KEY AUTO_INCREMENT,
                `payment_id` VARCHAR(64) NOT NULL UNIQUE,
                `transaction_id` CHAR(32) NOT NULL,
                `amount_usd` VARCHAR(32) NOT NULL,
                `amount` VARCHAR(32) NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `created_at` INT NOT NULL,
                KEY `idx.stegopay_payment.transaction` (`transaction_id`)
            )' . $tail,
            'CREATE TABLE IF NOT EXISTS `stegopay_claim` (
                `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
                `created_at` INT NOT NULL
            )' . $tail,
            // Shopware's return link for each transaction (too long to send: the API gets a short link that forwards here)
            'CREATE TABLE IF NOT EXISTS `stegopay_return` (
                `transaction_id` CHAR(32) NOT NULL PRIMARY KEY,
                `url` TEXT NOT NULL,
                `created_at` INT NOT NULL
            )' . $tail,
            'CREATE TABLE IF NOT EXISTS `stegopay_rate` (
                `currency` CHAR(3) NOT NULL PRIMARY KEY,
                `rate` VARCHAR(32) NOT NULL,
                `fetched_at` INT NOT NULL
            )' . $tail,
        ];
    }

    /** Order key sent with the payment: ties it to this shop, so a sibling shop on the same account can't pay our order. */
    public function orderKey(string $transactionId): string
    {
        $secret = (string) $this->config->getString(self::STORE_KEY);
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
            $this->config->set(self::STORE_KEY, $secret);
        }
        return substr(hash_hmac('sha256', 'transaction:' . $transactionId, $secret), 0, 32);
    }

    // ------------------------------------------------------------------ Store

    public function order(string $id): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $id)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT LOWER(HEX(t.`order_id`)) AS `order_id`, t.`amount`, s.`technical_name` AS `state`, o.`order_number`, c.`iso_code`
             FROM `order_transaction` t
             INNER JOIN `state_machine_state` s ON s.`id` = t.`state_id`
             INNER JOIN `order` o ON o.`id` = t.`order_id` AND o.`version_id` = t.`order_version_id`
             INNER JOIN `currency` c ON c.`id` = o.`currency_id`
             WHERE t.`id` = :id AND t.`version_id` = :live',
            ['id' => hex2bin($id), 'live' => hex2bin(self::LIVE_VERSION)]
        );
        if (!$row) {
            return null;
        }
        $amount = json_decode((string) $row['amount'], true);
        $total = is_array($amount) ? ($amount['totalPrice'] ?? null) : null;
        if ((!is_int($total) && !is_float($total)) || $total < 0) {
            $this->log('error', 'order transaction has no readable amount', ['transaction' => $id]);
            return null;
        }
        $paid = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM `order_transaction` t
             INNER JOIN `state_machine_state` s ON s.`id` = t.`state_id`
             WHERE t.`order_id` = :order AND t.`version_id` = :live AND s.`technical_name` IN ('" . implode("', '", self::PAID) . "')",
            ['order' => hex2bin((string) $row['order_id']), 'live' => hex2bin(self::LIVE_VERSION)]
        ) > 0;
        $state = (string) $row['state'];
        return [
            'id' => $id,
            'key' => $this->orderKey($id),
            'total' => Money::norm(rtrim(rtrim(sprintf('%.8F', $total), '0'), '.')),
            'currency' => strtoupper((string) $row['iso_code']),
            // another transaction of the order already paid: this one must not be marked paid too
            'needs_payment' => in_array($state, self::PAYABLE, true) && !$paid,
            'paid' => $paid,
            'status' => str_replace('_', ' ', $state),
            'number' => (string) $row['order_number'],
        ];
    }

    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        $now = (int) call_user_func($this->clock);
        $cached = $this->db->fetchAssociative('SELECT `rate`, `fetched_at` FROM `stegopay_rate` WHERE `currency` = :c', ['c' => $currency]);
        if ($cached && $now - (int) $cached['fetched_at'] < self::RATE_TTL && preg_match('/^\d+(\.\d+)?$/', (string) $cached['rate'])) {
            return (string) $cached['rate'];
        }
        $body = call_user_func($this->http, self::RATES . '?base=' . $currency . '&symbols=USD');
        $j = is_string($body) ? json_decode($body, true) : null;
        $usd = is_array($j) ? ($j['rates']['USD'] ?? null) : null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency);
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        $this->db->executeStatement('REPLACE INTO `stegopay_rate` (`currency`, `rate`, `fetched_at`) VALUES (:c, :r, :t)',
                                    ['c' => $currency, 'r' => $rate, 't' => $now]);
        return $rate;
    }

    public function lastPayment(string $orderId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT `payment_id`, `amount_usd`, `amount`, `currency`, `created_at` FROM `stegopay_payment`
             WHERE `transaction_id` = :t ORDER BY `id` DESC LIMIT 1',
            ['t' => $orderId]
        );
        if (!$row) {
            return null;
        }
        $row['created_at'] = (int) $row['created_at'];
        return $row;
    }

    public function savePayment(string $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $this->db->executeStatement(
            'INSERT INTO `stegopay_payment` (`payment_id`, `transaction_id`, `amount_usd`, `amount`, `currency`, `created_at`) VALUES (:p, :t, :u, :a, :c, :n)',
            ['p' => $paymentId, 't' => $orderId, 'u' => $amountUsd, 'a' => $amount, 'c' => $currency, 'n' => $now]
        );
    }

    /** Shopware's return link for a transaction, the newest one (each pay() makes a new token). */
    public function saveReturn(string $transactionId, string $url): void
    {
        $this->db->executeStatement('REPLACE INTO `stegopay_return` (`transaction_id`, `url`, `created_at`) VALUES (:t, :u, :n)',
                                    ['t' => $transactionId, 'u' => $url, 'n' => (int) call_user_func($this->clock)]);
    }

    public function returnUrl(string $transactionId): ?string
    {
        $u = $this->db->fetchOne('SELECT `url` FROM `stegopay_return` WHERE `transaction_id` = :t', ['t' => $transactionId]);
        return is_string($u) && $u !== '' ? $u : null;
    }

    public function claim(string $paymentId): bool
    {
        // one row per payment id (primary key): of two webhooks at once, only one inserts it
        return (int) $this->db->executeStatement(
            'INSERT IGNORE INTO `stegopay_claim` (`payment_id`, `created_at`) VALUES (:p, :n)',
            ['p' => $paymentId, 'n' => (int) call_user_func($this->clock)]
        ) === 1;
    }

    public function unclaim(string $paymentId): void
    {
        $this->db->executeStatement('DELETE FROM `stegopay_claim` WHERE `payment_id` = :p', ['p' => $paymentId]);
    }

    public function complete(string $orderId, string $paymentId, string $note): void
    {
        $this->orderOf($orderId);
        // the payment id on the transaction, then "paid" through the state machine with the note in its history
        $this->transactions->update([['id' => $orderId, 'customFields' => [self::PAYMENT_FIELD => $paymentId]]], $this->context);
        $this->states->transition(new Transition('order_transaction', $orderId, 'paid', 'stateId', $note), $this->context);
        $this->addNote($this->orderOf($orderId), $note);
    }

    public function hold(string $orderId, string $note): void
    {
        $order = $this->orderOf($orderId);
        $this->orders->update([['id' => $order, 'tags' => [['id' => self::REVIEW_TAG_ID, 'name' => self::REVIEW_TAG_NAME]]]], $this->context);
        $this->addNote($order, $note);
        $this->log('warning', $note, ['transaction' => $orderId]);
    }

    public function note(string $orderId, string $note): void
    {
        $order = $this->orderOfOrNull($orderId);
        if ($order !== null) {
            $this->addNote($order, $note);
        }
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $this->logger->log($level, 'StegoPay crypto payments: ' . $message, $context);
    }

    // ------------------------------------------------------------------ helpers

    private function orderOfOrNull(string $transactionId): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $transactionId)) {
            return null;
        }
        $order = $this->db->fetchOne(
            'SELECT LOWER(HEX(`order_id`)) FROM `order_transaction` WHERE `id` = :id AND `version_id` = :live',
            ['id' => hex2bin($transactionId), 'live' => hex2bin(self::LIVE_VERSION)]
        );
        return is_string($order) && $order !== '' ? $order : null;
    }

    private function orderOf(string $transactionId): string
    {
        $order = $this->orderOfOrNull($transactionId);
        if ($order === null) {
            throw new \RuntimeException('order transaction ' . $transactionId . ' not found');
        }
        return $order;
    }

    /** Appends a dated line to the order's "Crypto payment" custom field (the newest last). */
    private function addNote(string $orderId, string $note): void
    {
        $raw = $this->db->fetchOne('SELECT `custom_fields` FROM `order` WHERE `id` = :id AND `version_id` = :live',
                                   ['id' => hex2bin($orderId), 'live' => hex2bin(self::LIVE_VERSION)]);
        $fields = is_string($raw) ? json_decode($raw, true) : null;
        $old = is_array($fields) && is_string($fields[self::NOTES_FIELD] ?? null) ? $fields[self::NOTES_FIELD] : '';
        $line = gmdate('Y-m-d H:i', (int) call_user_func($this->clock)) . ' UTC: ' . htmlspecialchars($note, ENT_QUOTES);
        $new = $old === '' ? $line : $old . '<br>' . $line;
        if (strlen($new) > self::MAX_NOTES) {
            $new = substr($new, -self::MAX_NOTES);
        }
        $this->orders->update([['id' => $orderId, 'customFields' => [self::NOTES_FIELD => $new]]], $this->context);
    }

    public static function httpGet(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
                                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
                                CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ($body === false || $code !== 200) ? null : (string) $body;
    }
}
