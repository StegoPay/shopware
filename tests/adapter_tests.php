<?php
/**
 * ShopwareStore against stand-ins for Shopware's DBAL connection (in-memory SQLite holding the few columns of
 * Shopware's tables it reads, plus the plugin's own tables from its schema), the state machine, the order and
 * order transaction repositories, the system config and the logger.
 */

namespace Shopware\Core\System\StateMachine {
    if (!class_exists(Transition::class)) {
        /** Same constructor and getters as Shopware 6.7's Transition. */
        class Transition
        {
            private $e, $id, $name, $field, $comment;
            public function __construct(string $entityName, string $entityId, string $transitionName, string $stateFieldName, ?string $internalComment = null)
            {
                [$this->e, $this->id, $this->name, $this->field, $this->comment] = [$entityName, $entityId, $transitionName, $stateFieldName, $internalComment];
            }
            public function getEntityName(): string { return $this->e; }
            public function getEntityId(): string { return $this->id; }
            public function getTransitionName(): string { return $this->name; }
            public function getStateFieldName(): string { return $this->field; }
            public function getInternalComment(): ?string { return $this->comment; }
        }
    }
}

namespace {

use StegoPay\Shopware\Core\{Client, Logic};
use StegoPay\Shopware\ShopwareStore;

const LIVE = ShopwareStore::LIVE_VERSION;
const ORDER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const OTHER_TX = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const DRAFT = 'cccccccccccccccccccccccccccccccc';   // a version other than live (an order being edited in the admin)

/** Doctrine DBAL's Connection, as far as ShopwareStore uses it, on SQLite. */
final class SwDb
{
    public $pdo;
    public $dead = false;
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach ([
            'CREATE TABLE `state_machine_state` (`id` BLOB, `technical_name` TEXT)',
            'CREATE TABLE `currency` (`id` BLOB, `iso_code` TEXT)',
            'CREATE TABLE `order` (`id` BLOB, `version_id` BLOB, `order_number` TEXT, `currency_id` BLOB, `custom_fields` TEXT)',
            'CREATE TABLE `order_transaction` (`id` BLOB, `version_id` BLOB, `order_id` BLOB, `order_version_id` BLOB, `state_id` BLOB, `amount` TEXT, `custom_fields` TEXT)',
            'CREATE TABLE `order_tag` (`order_id` BLOB, `tag_id` BLOB)',
            'CREATE TABLE `tag` (`id` BLOB, `name` TEXT)',
        ] as $sql) {
            $this->pdo->exec($sql);
        }
        foreach (ShopwareStore::schema() as $sql) {
            $this->executeStatement($sql);
        }
    }
    private function run(string $sql, array $params)
    {
        if ($this->dead) {
            throw new RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }
        $sql = str_replace(['INSERT IGNORE', 'AUTO_INCREMENT'], ['INSERT OR IGNORE', 'AUTOINCREMENT'], $sql);
        $sql = preg_replace('/,\s*KEY `[^`]+` \([^)]*\)/', '', $sql);
        $sql = preg_replace('/\)\s*ENGINE=\w+ DEFAULT CHARSET=\w+ COLLATE=\w+$/', ')', $sql);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st;
    }
    public function fetchAssociative(string $sql, array $params = []) { $r = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC); return $r === false ? false : $r; }
    public function fetchOne(string $sql, array $params = []) { return $this->run($sql, $params)->fetchColumn(); }
    public function executeStatement(string $sql, array $params = []): int { return $this->run($sql, $params)->rowCount(); }
    public function q(string $sql, array $params = []) { return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC); }
}

final class SwStates
{
    public $calls = [];   // [transaction, action, comment]
    public $fail = false;
    private $db;
    // order_transaction.state "paid" transitions in Shopware 6.7
    const PAID_FROM = ['open', 'in_progress', 'reminded', 'failed', 'cancelled', 'paid_partially', 'authorized'];
    public function __construct(SwDb $db) { $this->db = $db; }
    public function transition($t, $context)
    {
        if ($this->fail) { throw new RuntimeException('state machine down'); }
        if ($t->getEntityName() !== 'order_transaction' || $t->getStateFieldName() !== 'stateId' || $t->getTransitionName() !== 'paid') {
            throw new RuntimeException('unexpected transition');
        }
        $from = $this->db->fetchOne('SELECT s.technical_name FROM order_transaction t JOIN state_machine_state s ON s.id = t.state_id WHERE t.id = :i AND t.version_id = :v',
                                    ['i' => hex2bin($t->getEntityId()), 'v' => hex2bin(LIVE)]);
        if (!in_array($from, self::PAID_FROM, true)) {
            throw new RuntimeException("Illegal transition \"paid\" from state \"$from\"");
        }
        $this->db->executeStatement('UPDATE order_transaction SET state_id = (SELECT id FROM state_machine_state WHERE technical_name = :s) WHERE id = :i AND version_id = :v',
                                    ['s' => 'paid', 'i' => hex2bin($t->getEntityId()), 'v' => hex2bin(LIVE)]);
        $this->calls[] = [$t->getEntityId(), 'paid', $t->getInternalComment()];
    }
}

/** order.repository / order_transaction.repository: update() with customFields (merged) and tags. */
final class SwRepo
{
    public $calls = [];
    public $fail = false;
    private $db, $table;
    public function __construct(SwDb $db, string $table) { $this->db = $db; $this->table = $table; }
    public function update(array $rows, $context)
    {
        if ($this->fail) { throw new RuntimeException('write failed'); }
        foreach ($rows as $row) {
            $this->calls[] = $row;
            $key = ['i' => hex2bin($row['id']), 'v' => hex2bin(LIVE)];
            if (isset($row['customFields'])) {
                $cur = json_decode((string) $this->db->fetchOne("SELECT custom_fields FROM `{$this->table}` WHERE id = :i AND version_id = :v", $key), true) ?: [];
                $this->db->executeStatement("UPDATE `{$this->table}` SET custom_fields = :c WHERE id = :i AND version_id = :v",
                                            ['c' => json_encode($row['customFields'] + $cur)] + $key);
            }
            foreach ($row['tags'] ?? [] as $tag) {
                if (!$this->db->fetchOne('SELECT COUNT(*) FROM tag WHERE id = :t', ['t' => hex2bin($tag['id'])])) {
                    $this->db->executeStatement('INSERT INTO tag (id, name) VALUES (:t, :n)', ['t' => hex2bin($tag['id']), 'n' => $tag['name']]);
                }
                if (!$this->db->fetchOne('SELECT COUNT(*) FROM order_tag WHERE order_id = :o AND tag_id = :t', ['o' => hex2bin($row['id']), 't' => hex2bin($tag['id'])])) {
                    $this->db->executeStatement('INSERT INTO order_tag (order_id, tag_id) VALUES (:o, :t)', ['o' => hex2bin($row['id']), 't' => hex2bin($tag['id'])]);
                }
            }
        }
    }
}

final class SwConfig
{
    public $v = [];
    public function get(string $k) { return $this->v[$k] ?? null; }
    public function getString(string $k): string { return (string) ($this->v[$k] ?? ''); }
    public function set(string $k, $value): void { $this->v[$k] = $value; }
}

final class SwLogger
{
    public $lines = [];
    public function log($level, $message, array $context = []) { $this->lines[] = [$level, $message, $context]; }
}

function swWorld(array $tx = []): object
{
    $db = new SwDb();
    foreach (['open', 'in_progress', 'reminded', 'failed', 'paid', 'paid_partially', 'cancelled', 'refunded', 'authorized', 'unconfirmed', 'chargeback'] as $i => $s) {
        $db->executeStatement('INSERT INTO state_machine_state (id, technical_name) VALUES (:i, :s)', ['i' => hex2bin(sprintf('%032x', 100 + $i)), 's' => $s]);
    }
    $db->executeStatement("INSERT INTO currency (id, iso_code) VALUES (:e, 'EUR'), (:u, 'USD')", ['e' => hex2bin(str_repeat('e', 32)), 'u' => hex2bin(str_repeat('d', 32))]);
    foreach ([LIVE, DRAFT] as $v) {
        $db->executeStatement("INSERT INTO `order` (id, version_id, order_number, currency_id, custom_fields) VALUES (:o, :v, '10007', :c, :f)",
                              ['o' => hex2bin(ORDER), 'v' => hex2bin($v), 'c' => hex2bin(str_repeat($tx['currency'] ?? 'e', 32)), 'f' => '{"other_plugin":"keep me"}']);
    }
    swAddTx($db, TX, $tx['state'] ?? 'open', $tx['amount'] ?? '{"unitPrice":52.0,"quantity":1,"totalPrice":52.0}');
    $o = (object) ['db' => $db, 'states' => new SwStates($db), 'orders' => new SwRepo($db, 'order'), 'transactions' => new SwRepo($db, 'order_transaction'),
                   'config' => new SwConfig(), 'logger' => new SwLogger(), 'net' => new class { public $calls = 0; public $last; public $body = '{"amount":1.0,"base":"EUR","date":"2026-12-30","rates":{"USD":1.0597}}'; },
                   'clock' => new class { public $t = NOW; }];
    $o->config->v[ShopwareStore::STORE_KEY] = str_repeat('ab', 32);
    $o->st = new ShopwareStore($o->db, $o->states, $o->orders, $o->transactions, $o->config, $o->logger, (object) ['context' => 'system'],
                               function ($url) use ($o) { $o->net->calls++; $o->net->last = $url; return $o->net->body; },
                               function () use ($o) { return $o->clock->t; });
    return $o;
}
function swAddTx(SwDb $db, string $id, string $state, string $amount, string $version = LIVE): void
{
    $db->executeStatement('INSERT INTO order_transaction (id, version_id, order_id, order_version_id, state_id, amount, custom_fields)
                           VALUES (:i, :v, :o, :v, (SELECT id FROM state_machine_state WHERE technical_name = :s), :a, NULL)',
                          ['i' => hex2bin($id), 'v' => hex2bin($version), 'o' => hex2bin(ORDER), 's' => $state, 'a' => $amount]);
}
function swState(object $w, string $id = TX): string
{
    return (string) $w->db->fetchOne('SELECT s.technical_name FROM order_transaction t JOIN state_machine_state s ON s.id = t.state_id WHERE t.id = :i AND t.version_id = :v',
                                     ['i' => hex2bin($id), 'v' => hex2bin(LIVE)]);
}
function swFields(object $w, string $table, string $id): array
{
    return json_decode((string) $w->db->fetchOne("SELECT custom_fields FROM `$table` WHERE id = :i AND version_id = :v", ['i' => hex2bin($id), 'v' => hex2bin(LIVE)]), true) ?: [];
}

// ------------------------------------------------------------------ adapter tests

t('sw order(): an open EUR transaction, its order number, and a key tied to this shop', function () {
    $w = swWorld();
    eq($w->st->order(TX), ['id' => TX, 'key' => substr(hash_hmac('sha256', 'transaction:' . TX, str_repeat('ab', 32)), 0, 32), 'total' => '52.00',
                           'currency' => 'EUR', 'needs_payment' => true, 'paid' => false, 'status' => 'open', 'number' => '10007']);
    $w->config->v[ShopwareStore::STORE_KEY] = str_repeat('cd', 32);
    eq($w->st->order(TX)['key'] === substr(hash_hmac('sha256', 'transaction:' . TX, str_repeat('ab', 32)), 0, 32), false, 'another shop, another key');
});
t('sw order(): no store key yet: one is made and kept', function () {
    $w = swWorld();
    unset($w->config->v[ShopwareStore::STORE_KEY]);
    $k = $w->st->order(TX)['key'];
    eq([strlen($w->config->v[ShopwareStore::STORE_KEY]), $w->st->order(TX)['key']], [64, $k]);
});
t('sw order(): open, in progress, reminded and failed can be paid; paid is paid; cancelled, refunded, unconfirmed are neither', function () {
    foreach ([['open', true, false], ['in_progress', true, false], ['reminded', true, false], ['failed', true, false], ['paid', false, true],
              ['paid_partially', false, true], ['refunded', false, true], ['cancelled', false, false], ['unconfirmed', false, false]] as list($s, $needs, $paid)) {
        $o = swWorld(['state' => $s])->st->order(TX);
        eq([$o['needs_payment'], $o['paid']], [$needs, $paid], $s);
    }
    eq(swWorld(['state' => 'in_progress'])->st->order(TX)['status'], 'in progress');
});
t('sw order(): another transaction of the same order already paid: this one must not be paid too', function () {
    $w = swWorld();
    swAddTx($w->db, OTHER_TX, 'paid', '{"totalPrice":52.0}');
    $o = $w->st->order(TX);
    eq([$o['needs_payment'], $o['paid']], [false, true]);
    $w = swWorld();
    swAddTx($w->db, OTHER_TX, 'paid', '{"totalPrice":52.0}', DRAFT);   // a draft version doesn't count
    eq($w->st->order(TX)['needs_payment'], true);
});
t('sw order(): amounts as Shopware stores them, in USD orders too; unreadable amounts, bad and unknown ids give null', function () {
    foreach ([['{"totalPrice":52}', '52.00'], ['{"totalPrice":19.995}', '20.00'], ['{"totalPrice":0.1}', '0.10']] as list($a, $out)) {
        eq(swWorld(['amount' => $a])->st->order(TX)['total'], $out, $a);
    }
    eq(swWorld(['currency' => 'd'])->st->order(TX)['currency'], 'USD');
    $w = swWorld(['amount' => '{"totalPrice":"52.00"}']);
    eq($w->st->order(TX), null);
    eq($w->logger->lines[0][0], 'error');
    eq(swWorld(['amount' => '{"totalPrice":-1}'])->st->order(TX), null);
    $w = swWorld();
    eq([$w->st->order(OTHER_TX), $w->st->order('7'), $w->st->order(strtoupper(TX))], [null, null, null]);
});
t('sw usdRate(): ECB rate fetched once, kept in the rate table for an hour, then fetched again', function () {
    $w = swWorld();
    eq($w->st->usdRate('EUR'), '1.0597');
    eq($w->net->last, 'https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD');
    $w->net->body = '{"rates":{"USD":1.2}}';
    $w->clock->t += 3599;
    eq([$w->st->usdRate('EUR'), $w->net->calls], ['1.0597', 1]);
    $w->clock->t += 2;
    eq([$w->st->usdRate('EUR'), $w->net->calls], ['1.2', 2]);
    eq($w->db->q('SELECT currency, rate FROM stegopay_rate'), [['currency' => 'EUR', 'rate' => '1.2']]);
});
t('sw usdRate(): failed or odd answers give no rate and an error log; bad codes are not fetched', function () {
    $w = swWorld();
    foreach ([null, 'x', '{"rates":{"USD":-1}}', '{}'] as $b) {
        $w->net->body = $b;
        eq($w->st->usdRate('GBP'), null);
    }
    eq([count($w->logger->lines), $w->logger->lines[0][0]], [4, 'error']);
    $n = $w->net->calls;
    eq([$w->st->usdRate('gbp'), $w->st->usdRate('GB'), $w->net->calls], [null, null, $n]);
});
t('sw saveReturn()/returnUrl(): one return link per transaction, the newest kept', function () {
    $w = swWorld();
    eq($w->st->returnUrl(TX), null);
    $w->st->saveReturn(TX, 'https://shop.example/payment/finalize-transaction?_sw_payment_token=first');
    $w->st->saveReturn(TX, 'https://shop.example/payment/finalize-transaction?_sw_payment_token=second');
    eq([$w->st->returnUrl(TX), $w->st->returnUrl(str_repeat('0', 32))], ['https://shop.example/payment/finalize-transaction?_sw_payment_token=second', null]);
    eq((int) $w->db->fetchOne('SELECT COUNT(*) FROM stegopay_return'), 1);
});
t('sw savePayment()/lastPayment(): the newest payment of that transaction', function () {
    $w = swWorld();
    eq($w->st->lastPayment(TX), null);
    $w->st->savePayment(TX, 'pay_a', '55.10', '52.00', 'EUR', NOW);
    $w->st->savePayment(TX, "pay_b'x", '56.00', '52.85', 'EUR', NOW);
    $w->st->savePayment(OTHER_TX, 'pay_c', '1.00', '1.00', 'USD', NOW + 1);
    eq($w->st->lastPayment(TX), ['payment_id' => "pay_b'x", 'amount_usd' => '56.00', 'amount' => '52.85', 'currency' => 'EUR', 'created_at' => NOW]);
});
t('sw claim(): once per payment id; unclaim() lets a retry claim it', function () {
    $w = swWorld();
    eq([$w->st->claim('pay_x'), $w->st->claim('pay_x'), $w->st->claim('pay_y')], [true, false, true]);
    $w->st->unclaim('pay_x');
    eq([$w->st->claim('pay_x'), $w->st->claim('pay_x')], [true, false]);
    eq(count($w->db->q('SELECT * FROM stegopay_claim')), 2);
});
t('sw complete(): payment id on the transaction, "paid" through the state machine with the note, the note on the order', function () {
    $w = swWorld();
    $w->st->complete(TX, 'pay_1', 'Crypto payment pay_1 received.');
    eq(swFields($w, 'order_transaction', TX), ['stegopay_payment_id' => 'pay_1']);
    eq([$w->states->calls, swState($w)], [[[TX, 'paid', 'Crypto payment pay_1 received.']], 'paid']);
    eq(swFields($w, 'order', ORDER), ['stegopay_notes' => '2026-12-31 06:53 UTC: Crypto payment pay_1 received.', 'other_plugin' => 'keep me']);
});
t('sw complete(): unknown transaction, or a state that has no "paid" transition, throws', function () {
    $w = swWorld();
    throwsMsg(function () use ($w) { $w->st->complete(OTHER_TX, 'pay_1', 'x'); }, '/not found/');
    $w = swWorld(['state' => 'refunded']);
    throwsMsg(function () use ($w) { $w->st->complete(TX, 'pay_1', 'x'); }, '/Illegal transition/');
    eq(swState($w), 'refunded');
});
t('sw hold(): the "check needed" tag, the note, and a warning in the log; unknown transaction throws', function () {
    $w = swWorld();
    $w->st->hold(TX, 'short <by> 1 USD');
    $w->st->hold(TX, 'again');
    eq($w->db->q('SELECT LOWER(HEX(tag_id)) AS t FROM order_tag'), [['t' => ShopwareStore::REVIEW_TAG_ID]]);
    eq($w->db->q('SELECT name FROM tag'), [['name' => 'Crypto payment: check needed']]);
    eq(swFields($w, 'order', ORDER)['stegopay_notes'], '2026-12-31 06:53 UTC: short &lt;by&gt; 1 USD<br>2026-12-31 06:53 UTC: again');
    eq([$w->logger->lines[0][0], swState($w)], ['warning', 'open']);
    throwsMsg(function () use ($w) { $w->st->hold(OTHER_TX, 'x'); }, '/not found/');
});
t('sw note(): dated lines, newest last, other custom fields kept; unknown transactions ignored', function () {
    $w = swWorld();
    $w->st->note(TX, 'one');
    $w->clock->t += 3600;
    $w->st->note(TX, 'two');
    $w->st->note(OTHER_TX, 'nobody');
    $w->st->note('nothex', 'nobody');
    eq(swFields($w, 'order', ORDER), ['stegopay_notes' => '2026-12-31 06:53 UTC: one<br>2026-12-31 07:53 UTC: two', 'other_plugin' => 'keep me']);
});
t('sw log(): level, a prefix, and the context', function () {
    $w = swWorld();
    $w->st->log('info', 'hm', ['transaction' => TX]);
    eq($w->logger->lines, [['info', 'StegoPay crypto payments: hm', ['transaction' => TX]]]);
});
t('sw end to end: EUR 52.00 -> USD 55.10, paid webhook marks the transaction paid once', function () use ($OPTS, $URLS) {
    $w = swWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(TX, $URLS, $s, $c, $w->st, NOW);
    eq($api->calls[0][2]['amount_usd'], '55.10');
    eq($api->calls[0][2]['description'], 'Order #10007');
    eq($api->calls[0][2]['metadata'], ['order_id' => TX, 'order_key' => $w->st->orderKey(TX), 'amount' => '52.00', 'currency' => 'EUR']);
    $api->payments['pay_test1']['status'] = 'paid';
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'already recorded']);
    eq([count($w->states->calls), swState($w), swFields($w, 'order_transaction', TX)], [1, 'paid', ['stegopay_payment_id' => 'pay_test1']]);
});
t('sw end to end: the buyer switched method and that one got paid; the crypto payment then gets a paid-twice note only', function () use ($OPTS, $URLS) {
    $w = swWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(TX, $URLS, $s, $c, $w->st, NOW);
    swAddTx($w->db, OTHER_TX, 'paid', '{"totalPrice":52.0}');
    $api->payments['pay_test1']['status'] = 'paid';
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq([$w->states->calls, swState($w)], [[], 'open']);
    eq((bool) preg_match('/paid twice/', swFields($w, 'order', ORDER)['stegopay_notes']), true);
});
t('sw end to end: a sibling shop\'s payment (other store key) is ignored', function () use ($OPTS, $URLS) {
    $w = swWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(TX, $URLS, $s, $c, $w->st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    $w->config->v[ShopwareStore::STORE_KEY] = str_repeat('ef', 32);
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ignored']);
    eq(swState($w), 'open');
});
t('sw end to end: the state machine fails -> 500, unclaimed, and the retry marks it paid', function () use ($OPTS, $URLS) {
    $w = swWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(TX, $URLS, $s, $c, $w->st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    $w->states->fail = true;
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s)[0], 500);
    eq(count($w->db->q('SELECT * FROM stegopay_claim')), 0);
    $w->states->fail = false;
    eq(hook($api, $c, $w->st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq(swState($w), 'paid');
});

}
