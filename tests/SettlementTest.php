<?php

declare(strict_types=1);

/**
 * From the address of an order to its order status, and every case in which a payment does not simply arrive.
 * The chain and the shop are stand-ins (tests/shop.php); the payment code runs unchanged.
 *
 * Order statuses: Pending waits for the payment, Processing is paid, Failed is short or invalid, Expired is expired or paid late.
 */

/** The cron job of OpenCart. */
const HOURLY = HOUR + 10;

// ---- Exact payment on time -----------------------------------------------------------------------------------
$s = new Shop();
$a = $s->open(1);
assertEquals(ADDRESS_0, $a, 'The first order gets m/0/0');
$tx = $s->pay($a, Q_SATS);
$r = $s->poll(1);
assertTrue($r['state'] === 'seen' && $s->status(1) === 'Pending' && $s->history(1) === [], 'Unconfirmed payment: seen, the order waits');
$s->confirm($tx);
$r = $s->poll(1);
assertTrue($r['state'] === 'paid' && $s->status(1) === 'Processing', 'One confirmation: the order is paid');
assertTrue($s->told(1, 'Fully paid and settled.') === 1 && $s->told(1, $tx . ':0 71428572 sats') === 1, 'The order history has the payment');
$row = $s->row(1);
assertTrue($row['state'] === 'paid' && (int) $row['credited'] === 1 && (int) $s->outputs(1)[0]['counted'] === 1, 'The payment is marked as counted');
for ($i = 0; $i < 3; $i++) {
    $s->poll(1);
    $s->cron(HOURLY);
}
assertEquals(1, count($s->history(1)), 'More polls and cron runs add nothing');
$view = $s->page(1);
assertTrue($view['state'] === 'paid' && $view['address'] === null, 'The page of a paid order shows no address');

$s = new Shop();
$a = $s->open(2);
$tx = $s->pay($a, Q_SATS);
$s->cron();
assertEquals('Pending', $s->status(2), 'Cron: an unconfirmed payment waits');
$s->confirm($tx);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(2), 'Cron: the order is paid with the page closed');

$s = new Shop([], ['payment_bitcoinsv_paid_status_id' => 15]);
$a = $s->open(3);
$tx = $s->pay($a, Q_SATS);
$s->poll(3);
assertTrue($s->status(3) === 'Paid' && $s->told(3, 'Full payment received; waiting for settlement.') === 1, 'A Paid (unconfirmed) status of its own is set when the payment is seen');
$s->confirm($tx);
$s->cron();
assertEquals('Processing', $s->status(3), 'Then the order is paid');

// ---- Older payments and own spends never count ---------------------------------------------------------------
$s = new Shop();
$s->pay(ADDRESS_0, Q_SATS);
$a = $s->open(4);
assertTrue($a !== ADDRESS_0, 'An address with an older payment is not given out');
$s->chain->addTx([[$a, Q_SATS]], $s->chain->tip - 10);
assertEquals('waiting', $s->poll(4)['state'], 'A transaction mined before the address was issued is ignored');
$first = $s->pay($a, 69_000_000, true);
$s->poll(4);
$s->chain->addTx([[$a, 50_000_000]], $s->chain->tip, [[$first, 0]]);
assertEquals('0.69000000', $s->poll(4)['received_bsv'], 'Change of a spend from the address is not a payment');

// ---- Split payment, tolerance, paid over ---------------------------------------------------------------------
$s = new Shop();
$a = $s->open(5);
$s->pay($a, 69_000_000, true);
$r = $s->poll(5);
assertTrue($r['state'] === 'partial' && $r['due_bsv'] === '0.02428572' && $r['uri'] === 'bitcoin:' . $a . '?sv&amount=0.02428572', 'Short payment in time: the page asks for the rest');
$s->pay($a, 2_428_572, true);
assertTrue($s->poll(5)['state'] === 'paid' && $s->status(5) === 'Processing', 'The rest completes it');

$s = new Shop(['tolerance' => '1']);
$a = $s->open(6);
$s->pay($a, 71_000_000, true);
assertTrue($s->poll(6)['state'] === 'paid', '99.4 percent is inside a tolerance of 1 percent');

$s = new Shop();
$a = $s->open(7);
$s->pay($a, 80_000_000, true);
$s->poll(7);
assertTrue($s->status(7) === 'Processing' && $s->told(7, 'Paid over: 8571428 satoshis (1.20 USD) more than due.') === 1, 'Paid over: paid, and the surplus is on the order');

// ---- Short, late and unconfirmed -----------------------------------------------------------------------------
$s = new Shop();
$a = $s->open(8);
$tx = $s->pay($a, 69_000_000, true);
$s->poll(8);
$r = $s->poll(8, 1200);
assertTrue($r['msg'] === 'closed_short' && $r['address'] === null, 'Short when the invoice expires: the page closes and shows no address');
assertTrue($s->status(8) === 'Failed' && $s->told(8, 'underpayment: received 0.69000000 BSV of 0.71428572 BSV expected to ' . $a . ' (tx ' . $tx . ')') === 1, 'The order has the underpayment');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, count($s->history(8)), 'The next cron runs do not repeat it');
$rest = $s->pay($a, 2_428_572, true);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(8, $rest) === 1 && count($s->history(8)) === 2 && $s->status(8) === 'Failed', 'The rest arrives after that: noted once, the order stays unpaid');

$s = new Shop();
$a = $s->open(62);
$one = $s->pay($a, 20_000_000, true);
$s->poll(62);
$two = $s->pay($a, 30_000_000, true);
$s->poll(62);
$s->poll(62, 1200);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(62, 'received 0.50000000 BSV of 0.71428572 BSV') === 1 && $s->told(62, $one) === 1 && $s->told(62, $two) === 1 && count($s->history(62)) === 1, 'Two partial payments that stay short: one line with the total and both transactions');

$s = new Shop();
$a = $s->open(63);
$s->poll(63, 1000);
$many = [];
for ($i = 0; $i < 40; $i++) {
    $many[] = $s->pay($a, 2_000_000, true);
}
for ($i = 0; $i < 3; $i++) {
    $s->poll(63);
}
for ($i = 0; $i < 3; $i++) {
    $s->cron(HOURLY);
}
assertEquals(40, count(array_filter($many, static fn (string $tx): bool => $s->told(63, $tx) === 1)), 'Forty small payments that arrive late: each transaction is on the order once');

$s = new Shop([], ['payment_bitcoinsv_expired_partialpayment_status_id' => 14]);
$a = $s->open(9);
$s->pay($a, 69_000_000, true);
$s->cron(1200);
$s->pay($a, 2_428_572, true);
$s->cron(HOURLY);
assertTrue($s->row(9)['outcome'] === 'late' && $s->status(9) === 'Expired' && $s->told(9, 'Paid late: the full payment arrived after the price expired.') >= 1, 'A late rest that reaches the amount: paid late');

$s = new Shop();
$a = $s->open(10);
$s->cron(1000);
$s->clock->time += 2000;
$tx = $s->pay($a, Q_SATS, true);
$s->cron();
assertTrue($s->row(10)['outcome'] === 'late' && $s->status(10) === 'Expired' && $s->told(10, 'Invoice was fully paid after expiration.') === 1, 'A full payment after the invoice expired never pays the order');
$r = $s->poll(10);
assertTrue($r['msg'] === 'closed_late' && $r['txid'] === $tx, 'The page says it with the transaction id');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(10, $tx), 'It is on the order once');

$s = new Shop();
$a = $s->open(11);
$s->cron(600);
$s->clock->time += 600;
$s->pay($a, Q_SATS, true);
$s->cron();
assertEquals('Processing', $s->status(11), 'Found by the first check after a gap across the deadline: on time');

$s = new Shop();
$a = $s->open(12);
$tx = $s->pay($a, Q_SATS);
$s->poll(12);
$s->cron(86400 + 1000);
assertTrue($s->row(12)['outcome'] === 'unconfirmed' && $s->status(12) === 'Failed' && $s->told(12, 'Invoice payment is invalid.') === 1, '24 hours without a confirmation: invalid');
$s->confirm($tx);
$s->cron(HOURLY);
assertEquals('Failed', $s->status(12), 'A block after that does not pay the order');

// ---- What the customer reads ---------------------------------------------------------------------------------
$texts = (static function (): array {
    $_ = [];
    require __DIR__ . '/../catalog/language/en-gb/payment/bitcoinsv.php';

    return $_;
})();
$controller = (string) file_get_contents(__DIR__ . '/../catalog/controller/payment/bitcoinsv.php');
foreach (['closed_short' => 8, 'closed_late' => 10, 'closed_unconfirmed' => 12] as $msg => $id) {
    $detail = (string) ($texts['pay_' . $msg . '_detail'] ?? '');
    assertTrue(stripos($detail, 'contact ') !== false && !str_contains($detail, 'resubmit'), $msg . ': a customer who paid is asked to make contact, not to pay again');
    assertTrue(($texts['pay_' . $msg] ?? '') !== '' && str_contains($controller, "'" . $msg . "'") && str_contains($controller, "'" . $msg . "_detail'"), $msg . ': the page gets both texts');
}
assertEquals('closed_unconfirmed', $s->poll(12)['msg'], 'A payment that was not confirmed in time has its own text');

// ---- A payment that drops ------------------------------------------------------------------------------------
$s = new Shop();
$a = $s->open(13);
$tx = $s->pay($a, Q_SATS);
$s->poll(13);
$s->chain->txs[$tx]['dropped'] = true;
assertEquals('seen', $s->poll(13)['state'], 'One answer without the payment does not hide it');
$s->poll(13);
$r = $s->poll(13);
assertTrue($r['state'] === 'waiting' && $r['dropped'] === true && $r['address'] === $a, 'Gone for 2 minutes: waiting again, with a line about it');
assertEquals(1, $s->told(13, 'transaction reverted or dropped: 0.71428572 BSV'), 'The order has it once');
$s->chain->txs[$tx]['dropped'] = false;
assertEquals('seen', $s->poll(13)['state'], 'It is back: seen again');

$s = new Shop();
$a = $s->open(14);
$tx = $s->pay($a, Q_SATS, true);
$s->poll(14);
$s->chain->txs[$tx]['dropped'] = true;
for ($i = 0; $i < 4; $i++) {
    $s->cron(HOURLY);
}
assertEquals('Processing', $s->status(14), 'A settled payment that one service no longer lists: the order is not changed');

// ---- The price -----------------------------------------------------------------------------------------------
$s = new Shop();
$a = $s->open(15);
assertEquals(Q_SATS, (int) $s->row(15)['quote_sats'], 'The amount is rounded up to the next satoshi');
$r = $s->poll(15, 1260);
assertTrue($r['state'] === 'expired' && $r['can_requote'] === true && $r['address'] === null, 'After 15 minutes without a payment: expired, a new price is possible');
$s->setRate(15.0);
$r = $s->poll(15, 1, 'requote');
assertTrue($r['state'] === 'waiting' && $r['quote_bsv'] === '0.66666667' && $r['address'] === $a, 'The new price keeps the address');
$s->pay($a, 10_000_000, true);
$s->poll(15);
$s->setRate(20.0);
$s->poll(15, 2000, 'requote');
$s->page(15);
assertEquals(66_666_667, (int) $s->row(15)['quote_sats'], 'No new price once a payment was seen');

$s = new Shop();
$s->open(16);
$s->cron(1000);
assertEquals('Expired', $s->status(16), 'No payment: the order expires');
assertTrue($s->page(16)['state'] === 'waiting' && $s->status(16) === 'Pending', 'The page is opened again: a new price, and the order waits again');

$s = new Shop();
$s->order(17, 1500.0, 'JPY');
$view = $s->page(17);
assertTrue($view['fiat_total'] === '1500' && $view['currency'] === 'JPY', 'JPY shows no decimals');

// ---- Closed orders -------------------------------------------------------------------------------------------
$s = new Shop();
$a = $s->open(18);
$s->setStatus(18, 2);
$tx = $s->pay($a, Q_SATS, true);
$r = $s->poll(18);
assertTrue($r['msg'] === 'closed_paid' && $s->told(18, 'arrived after the order was marked paid by hand') === 1, 'Paid by hand, then a BSV payment: noted');

foreach ([7 => 'Canceled', 11 => 'Refunded', 10 => 'Failed'] as $status => $name) {
    $s = new Shop();
    $a = $s->open(19);
    $tx = $s->pay($a, Q_SATS, true);
    $s->setStatus(19, $status);
    $r = $s->poll(19);
    assertTrue($r['state'] === 'closed' && $s->status(19) === $name && $s->told(19, 'arrived while the order is "' . $name . '"') === 1, $name . ': the payment does not pay the order and is noted');
    $s->setStatus(19, 1);
    $s->clock->time += 61;
    $s->page(19);
    assertEquals('Processing', $s->status(19), $name . ', set back to Pending: the payment counts when the page is opened');
}

$s = new Shop();
$a = $s->open(20);
$s->setStatus(20, 7);
$s->cron();
assertEquals('closed', $s->row(20)['state'], 'Canceled without a payment: closed');
$tx = $s->pay($a, Q_SATS, true);
$s->cron(HOURLY);
assertEquals(1, $s->told(20, $tx), 'A payment after that is noted');

// ---- More money after the order was paid ---------------------------------------------------------------------
$s = new Shop();
$a = $s->open(21);
$s->pay($a, Q_SATS, true);
$s->poll(21);
$second = $s->pay($a, Q_SATS);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(21, 'Another Bitcoin SV (BSV) payment arrived after this order was paid') === 1 && $s->told(21, $second) === 1, 'A second payment is noted once');

// ---- Policy Speed, test mode, one transaction for two orders -------------------------------------------------
foreach (['SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6] as $speed => $needed) {
    $s = new Shop(['policy_speed' => $speed]);
    $a = $s->open(22);
    $tx = $s->pay($a, Q_SATS);
    $s->confirm($tx, $needed - 1);
    assertTrue($s->poll(22)['state'] === 'seen' && $s->status(22) === 'Pending', $speed . ': ' . ($needed - 1) . ' confirmations are not enough');
    $s->blocks(1);
    assertTrue($s->poll(22)['state'] === 'paid' && $s->status(22) === 'Processing', $speed . ': paid at ' . $needed);
}

$s = new Shop(['tpub' => TEST_TPUB, 'test_mode' => true]);
assertTrue($s->open(23) === 'mrSeAixYDXL17YZm6VEcxn9REZ6jK8DDgL' && $s->chain->count('/v1/bsv/main/') === 0, 'Test mode uses the tpub and the test network');

$s = new Shop();
$a = $s->open(24);
$b = $s->open(25);
$tx = $s->chain->addTx([[$a, Q_SATS], [$b, Q_SATS]]);
$s->confirm($tx);
$s->cron();
assertTrue($s->status(24) === 'Processing' && $s->status(25) === 'Processing' && $s->told(24, $tx . ':0') === 1 && $s->told(25, $tx . ':1') === 1, 'One transaction pays two orders');

// ---- Many open orders in one cron run ------------------------------------------------------------------------
$s = new Shop();
$addresses = [];
for ($i = 100; $i < 145; $i++) {
    $addresses[$i] = $s->open($i);
}
assertEquals(45, count(array_unique($addresses)), 'Every order has its own address');
foreach ($addresses as $address) {
    $s->chain->addTx([[$address, Q_SATS]], $s->chain->tip + 1);
}
$s->blocks(1);
$before = $s->chain->count('/addresses/history/all');
$s->cron();
assertEquals(3, $s->chain->count('/addresses/history/all') - $before, '45 addresses take 3 calls of 20');
for ($i = 0; $i < 3; $i++) {
    $s->cron();
}
assertEquals(45, count(array_filter(array_keys($addresses), static fn (int $id): bool => $s->status($id) === 'Processing' && count($s->history($id)) === 1)), 'All 45 are paid, each once');

// ---- The page could not show an address ----------------------------------------------------------------------
$s = new Shop();
$s->chain->down = true;
$s->order(30);
$r = $s->page(30);
assertTrue($r['msg'] === 'not_ready_chain' && $r['address'] === null && $r['retry_in'] > 0, 'No chain data: no address is shown, and the page tries again');
$r = $s->poll(30);
assertTrue(($r['state'] ?? '') === 'not_ready', 'Still no data: the open page goes on trying');
$s->chain->down = false;
$r = $s->poll(30, 400);
assertTrue(($r['state'] ?? '') === 'waiting' && ($r['address'] ?? null) !== null, 'The data is back: the open page shows the address by itself');
assertEquals(['stale' => true], $s->poll(999, 1, 'requote'), 'No new price for an order without a payment page');

$s = new Shop();
$s->chain->rates = [];
$s->order(31);
assertTrue($s->page(31)['msg'] === 'not_ready_rate', 'No price: the page says so and shows no address');
$s->chain->rates = ['USD' => 14.0];
assertEquals('waiting', $s->poll(31)['state'], 'With a price the open page goes on');

// ---- Two page loads of a new order at once -------------------------------------------------------------------
if ($s->db->sqlite) {
    foreach ([1 => 'while the first one looks for an unused address', 2 => 'while the first one reads the chain height', 3 => 'while the first one reads the price'] as $call => $when) {
        $s = new Shop();
        $s->order(32);
        $calls = 0;
        $s->chain->onAnswer = static function () use (&$calls, $call): void {
            if (++$calls === $call) {
                Fiber::suspend('call');
            }
        };
        $views = [];
        $visit = static function () use ($s, &$views): void {
            $views[] = $s->page(32);
        };
        $one = new Fiber($visit);
        $two = new Fiber($visit);
        $one->start();
        $two->start();
        for ($i = 0; $i < 50 && !($one->isTerminated() && $two->isTerminated()); $i++) {
            foreach ([$one, $two] as $visitor) {
                if (!$visitor->isTerminated()) {
                    $visitor->resume();
                }
            }
        }
        assertTrue(count($views) === 2 && $views[0]['state'] === 'waiting' && $views[1]['state'] === 'waiting' && $views[0]['address'] === $views[1]['address'], 'Two page loads at once, the second ' . $when . ': both show the same address');
    }
}

// ---- An address without a payment is monitored for 24 hours --------------------------------------------------
$s = new Shop();
$s->open(33);
$s->cron(2 * HOUR);
assertEquals('open', $s->row(33)['state'], 'Two hours after the invoice expired it is still monitored');
$s->cron(23 * HOUR);
$s->cron(HOURLY);
$calls = count($s->chain->log);
$s->cron(HOURLY);
assertTrue($s->row(33)['state'] === 'expired' && count($s->chain->log) === $calls, 'After 24 hours the cron leaves it alone');
assertEquals('waiting', $s->page(33)['state'], 'The page opens it again with a new price');

// ---- The cron did not run for a day, or no data service answered ---------------------------------------------
$s = new Shop();
$a = $s->open(34);
$s->clock->time += 60;
$tx = $s->pay($a, Q_SATS, true);
$s->cron(26 * HOUR);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(34), 'Paid in time, first cron run 26 hours later: paid');

$s = new Shop();
$a = $s->open(35);
$s->cron(10 * HOUR);
$s->clock->time += HOUR;
$tx = $s->pay($a, Q_SATS, true);
$s->cron(24 * HOUR);
$s->cron(HOURLY);
assertTrue($s->status(35) === 'Expired' && $s->told(35, $tx) === 1, 'Paid late, then no cron run for a day: the order says it');

$s = new Shop();
$a = $s->open(36);
$s->clock->time += 60;
$s->pay($a, Q_SATS, true);
$s->chain->down = true;
for ($i = 0; $i < 26; $i++) {
    $s->cron(HOURLY);
}
$s->chain->down = false;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(36), 'Paid in time while no data service answered for 26 hours: paid');

$s = new Shop();
$a = $s->open(37);
$tx = $s->pay($a, Q_SATS);
$s->poll(37);
$s->confirm($tx);
$s->chain->down = true;
$s->poll(37, 25 * HOUR);
assertEquals('Pending', $s->status(37), 'Seen in time, then no data service answers for a day: a failed check does not make the payment invalid');
$s->chain->down = false;
$s->cron(HOURLY);
assertEquals('Processing', $s->status(37), 'It was confirmed in the meantime: paid');

$s = new Shop();
$s->open(38);
$s->cron(26 * HOUR);
assertEquals('open', $s->row(38)['state'], 'Nothing paid: one last check after the 24 hours');
$s->cron(HOURLY);
assertEquals('expired', $s->row(38)['state'], 'Then the address is left alone');
$calls = count($s->chain->log);
$s->cron(HOURLY);
assertEquals($calls, count($s->chain->log), 'It costs no more requests');

$s = new Shop();
$a = $s->open(39);
$s->pay($a, Q_SATS, true);
$s->poll(39);
$s->cron(HOURLY);
$second = $s->pay($a, Q_SATS, true);
$s->blocks(6);
$s->cron(40 * HOUR);
$s->cron(HOURLY);
assertEquals(1, $s->told(39, $second), 'A second payment for a paid order, then no cron run until the monitoring was over: noted');

$s = new Shop();
$a = $s->open(40);
$s->setStatus(40, 7);
$s->cron();
$tx = $s->pay($a, Q_SATS, true);
$end = (int) $s->row(40)['watch_until'];
$s->chain->failNext('txs', 503, 1);
$s->cron($end - $s->clock->time - 60);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(40, $tx), 'The last check of the monitoring got no full answer: it is made again, and the payment is noted');

// ---- Another order takes minutes in the same cron run --------------------------------------------------------
$s = new Shop();
$a1 = $s->open(41);
$s->clock->time += 100;
$a2 = $s->open(42);
$s->clock->time += 700;
$s->pay($a1, Q_SATS, true);
$s->clock->time += 80;
$s->orders->onMail = static function (int $id) use ($s, $a2): void {
    if ($id === 41) {
        $s->clock->time += 30;
        $s->pay($a2, Q_SATS, true);
        $s->clock->time += 150;
    }
};
$s->cron(2);
$s->orders->onMail = null;
assertTrue($s->status(41) === 'Processing' && $s->status(42) !== 'Processing', 'The second order was read before its payment arrived');
$s->cron(HOURLY);
assertEquals('Processing', $s->status(42), 'Its payment came in time while the shop sent the email of the first order: paid by the next run');

// ---- More money for an order that was closed after a first payment -------------------------------------------
foreach ([7 => 'canceled', 2 => 'paid another way', 11 => 'refunded'] as $status => $how) {
    $s = new Shop();
    $a = $s->open(43);
    $first = $s->pay($a, 20_000_000, true);
    $s->poll(43);
    $s->setStatus(43, $status);
    $s->cron();
    assertEquals(1, $s->told(43, $first), 'A partial payment, then the order is ' . $how . ': noted');
    $rest = $s->pay($a, Q_SATS - 20_000_000, true);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->told(43, $rest) === 1 && $s->told(43, $first) === 1, 'The rest arrives after the order is ' . $how . ': noted too, each payment once');
}

$s = new Shop();
$a = $s->open(44);
$s->setStatus(44, 7);
$s->cron();
$first = $s->pay($a, Q_SATS, true);
$s->cron(HOURLY);
$second = $s->pay($a, Q_SATS, true);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(44, $first) === 1 && $s->told(44, $second) === 1, 'Two payments for a canceled order: both are noted, each once');

$s = new Shop();
$a = $s->open(45);
$s->pay($a, 20_000_000, true);
$s->poll(45);
$s->setStatus(45, 7);
$s->cron();
$s->setStatus(45, 1);
$s->pay($a, Q_SATS - 20_000_000, true);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(45), 'Set back to Pending, and the rest arrived in time: the cron judges both parts and the order is paid');

// ---- A payment that drops and returns after the order was closed ---------------------------------------------
foreach ([7 => 'canceled', 2 => 'paid another way'] as $status => $how) {
    $s = new Shop();
    $a = $s->open(46);
    $tx = $s->pay($a, Q_SATS);
    $s->poll(46);
    $s->chain->txs[$tx]['dropped'] = true;
    $s->poll(46);
    $s->poll(46);
    $s->poll(46);
    assertEquals(1, $s->told(46, 'transaction reverted or dropped'), 'Dropped: noted');
    $s->setStatus(46, $status);
    $s->cron();
    $s->chain->txs[$tx]['dropped'] = false;
    $s->confirm($tx);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->told(46, 'Bitcoin SV (BSV) payment of 0.71428572 BSV') === 1, 'The order is ' . $how . ' and the dropped payment arrives after all: the merchant is told');
}

// Seen (with a line on the order), dropped, another payment is short, and then the first one arrives after all
$s = new Shop([], ['payment_bitcoinsv_paid_status_id' => 15]);
$a = $s->open(59);
$tx = $s->pay($a, Q_SATS);
$s->poll(59);
$s->chain->txs[$tx]['dropped'] = true;
$s->poll(59);
$s->poll(59);
$s->poll(59);
$s->pay($a, 20_000_000, true);
$s->poll(59, 1000);
$s->poll(59, 100);
assertEquals('short', $s->row(59)['outcome'], 'The payment is dropped and another one is short');
$s->chain->txs[$tx]['dropped'] = false;
$s->confirm($tx);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(59, 'Bitcoin SV (BSV) payment of 0.71428572 BSV'), 'The dropped payment arrives after all: the merchant is told');

// Dropped, and the invoice expired: this order gets no new price, so the customer needs a new order
$s = new Shop();
$a = $s->open(47);
$tx = $s->pay($a, Q_SATS);
$s->poll(47);
$s->chain->txs[$tx]['dropped'] = true;
$s->poll(47);
$s->poll(47);
$s->poll(47);
assertTrue(!$s->engine->needsNewOrder(47), 'Dropped, and the price is still valid: the customer can pay again on the same page');
assertEquals('invoice_expired', $s->poll(47, 1000)['msg'], 'The invoice expired without the payment');
assertTrue($s->engine->needsNewOrder(47), 'The customer needs a new order to pay again');
$s->chain->txs[$tx]['dropped'] = false;
$s->confirm($tx);
$s->cron();
assertTrue($s->status(47) === 'Processing' && !$s->engine->needsNewOrder(47), 'The first payment is back on the chain with its first time: it pays its order');
$s->open(48);
assertTrue(!$s->engine->needsNewOrder(48) && !$s->engine->needsNewOrder(999), 'An order without a payment does not need a new one');
$s->clock->time += 2000;
assertTrue(!$s->engine->needsNewOrder(48), 'It gets a new price instead');

// ---- A payment for an order that was deleted -----------------------------------------------------------------
$s = new Shop();
$a = $s->open(49);
$tx = $s->pay($a, Q_SATS, true);
$s->db->query('DELETE FROM `' . DB_PREFIX . 'order` WHERE `order_id` = 49');
$s->cron();
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->logged($tx), 'The order was deleted: the payment is in the error log of the shop, once');

// ---- An update from version 1.0.0 ----------------------------------------------------------------------------
$s = new Shop();
$a = $s->open(57);
$s->cron(1000);
$s->clock->time += 2000;
$tx = $s->pay($a, Q_SATS, true);
$s->cron();
$s->setStatus(57, 2);
// Version 1.0.0 left the payment without its mark and stopped before the end of the monitoring.
$s->db->query('UPDATE `' . DB_PREFIX . 'bitcoinsv_output` SET `noted` = 0');
$s->clock->time += 3 * 86400;
$lines = count($s->history(57));
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals($lines, count($s->history(57)), 'A late payment that the merchant accepted before the update: no second line');
$s->clock->time += 86400;
$calls = count($s->chain->log);
$s->cron(HOURLY);
assertEquals($calls, count($s->chain->log), 'After one last check the address is left alone');

// ---- PHP is stopped in the middle ----------------------------------------------------------------------------
// Before the note about a payment that ended short, late or unconfirmed
$s = new Shop();
$a = $s->open(50);
$tx = $s->pay($a, 69_000_000, true);
$s->poll(50);
$s->clock->time += 1200;
assertTrue($s->stopAt(fn () => $s->cron(), 'UPDATE `' . DB_PREFIX . 'order`'), 'Short payment: PHP stops before the order gets its note');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(50, $tx) >= 1, 'The next check writes it');

$s = new Shop();
$a = $s->open(51);
$s->cron(1000);
$s->clock->time += 2000;
$tx = $s->pay($a, Q_SATS, true);
assertTrue($s->stopAt(fn () => $s->cron(), "INSERT INTO `" . DB_PREFIX . "order_history`"), 'Late payment: PHP stops before the order gets its note');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(51, $tx), 'The next check writes it, once');

// Before the note about money that came after the order was paid, closed or ended
$cases = [
    'paid' => [2, static function (Shop $s, string $a): void {
        $s->pay($a, Q_SATS, true);
        $s->poll(52);
    }],
    'canceled' => [7, static function (Shop $s): void {
        $s->setStatus(52, 7);
        $s->cron();
    }],
    'short' => [10, static function (Shop $s, string $a): void {
        $s->pay($a, 10_000_000, true);
        $s->cron(1200);
    }],
    'late' => [14, static function (Shop $s, string $a): void {
        $s->cron(1000);
        $s->clock->time += 1000;
        $s->pay($a, Q_SATS, true);
        $s->cron();
    }],
];
foreach ($cases as $name => [$status, $prepare]) {
    $s = new Shop();
    $a = $s->open(52);
    $prepare($s, $a);
    $lines = count($s->history(52));
    $tx = $s->pay($a, 5_000_000, true);
    assertTrue($s->stopAt(fn () => $s->cron(HOURLY), 'UPDATE `' . DB_PREFIX . 'order`'), 'More money for a ' . $name . ' order: PHP stops before the note');
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->told(52, $tx) === 1 && count($s->history(52)) === $lines + 1, 'More money for a ' . $name . ' order: the next check writes the note, once, and nothing else');
}

// After the order was set to its Settled status, before the payment was marked as recorded
$s = new Shop();
$a = $s->open(53);
$tx = $s->pay($a, Q_SATS, true);
assertTrue($s->stopAfter(fn () => $s->cron(), 'INSERT INTO `' . DB_PREFIX . 'order_history`'), 'PHP stops right after the order was settled');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->status(53) === 'Processing' && $s->told(53, 'marked paid by hand') === 0 && count($s->history(53)) === 1, 'The next check knows its own payment: no false line about an order paid by hand');
assertEquals('paid', $s->row(53)['state'], 'The payment is marked as recorded');
$second = $s->pay($a, Q_SATS, true);
$s->cron(HOURLY);
assertEquals(1, $s->told(53, 'Another Bitcoin SV (BSV) payment arrived after this order was paid'), 'A second payment after that is noted as one');

$s = new Shop();
$a = $s->open(58);
$tx = $s->pay($a, Q_SATS, true);
assertTrue($s->stopAt(fn () => $s->cron(), 'INSERT INTO `' . DB_PREFIX . 'order_history`') && $s->status(58) === 'Processing' && $s->history(58) === [], 'PHP stops after the Settled status and before its line');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(58, $tx) === 1 && count($s->history(58)) === 1 && $s->row(58)['state'] === 'paid', 'The next check writes the line with the payment');

$s = new Shop();
$a = $s->open(60);
$tx = $s->pay($a, Q_SATS, true);
assertTrue($s->stopAfter(fn () => $s->cron(), 'SET `counted` = 1') && $s->status(60) === 'Pending', 'PHP stops after the payment was marked as counted and before the order was changed');
$s->setStatus(60, 7);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(60, $tx), 'The order is canceled before the next check: the payment is noted');

$s = new Shop();
$a = $s->open(61);
$tx = $s->pay($a, Q_SATS, true);
$s->stopAfter(fn () => $s->cron(), 'SET `counted` = 1');
$s->setStatus(61, 2);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(61, $tx) === 1 && $s->told(61, 'marked paid by hand') === 1 && $s->told(61, 'Another') === 0, 'The merchant marks it paid by hand before the next check: noted as such, once');

// The shop cannot send the email of the Settled status: the order is not changed yet, and the next check tries again
$s = new Shop();
$a = $s->open(54);
$s->pay($a, Q_SATS, true);
$s->orders->onMail = static function (): void {
    throw new Exception('Error: SMTP server not reached');
};
$r = $s->poll(54);
assertTrue($r['state'] === 'seen' && $r['delayed'] === true && $s->status(54) === 'Pending' && (int) $s->outputs(54)[0]['counted'] === 0 && (int) $s->row(54)['credited'] === 0, 'The email fails: the order waits, and nothing is marked');
$s->orders->onMail = null;
$s->cron();
assertTrue($s->status(54) === 'Processing' && count($s->history(54)) === 1, 'The next check settles it, once');

$s = new Shop();
$a = $s->open(55);
$s->poll(55, 1000);
$tx = $s->pay($a, Q_SATS, true);
$s->orders->onMail = static function (): void {
    throw new Exception('Error: SMTP server not reached');
};
$s->cron();
$s->orders->onMail = null;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(55, $tx), 'The email about a late payment fails: the next check writes the note');

// Something else in the shop fails after the order was changed
$s = new Shop();
$a = $s->open(56);
$s->pay($a, Q_SATS, true);
$s->orders->onChanged = static function (): void {
    throw new Exception('Error: another extension failed');
};
$r = $s->poll(56);
$s->orders->onChanged = null;
$s->cron(HOURLY);
assertTrue($r['state'] === 'paid' && $s->status(56) === 'Processing' && count($s->history(56)) === 1 && $s->row(56)['state'] === 'paid', 'An error after the order was settled: the payment is known as recorded');

// ---- More bad moments ----------------------------------------------------------------------------------------
// The chain height or the transaction cannot be read on the first check after 24 hours
foreach (['SPEED_LOWMEDIUM', 'SPEED_LOW'] as $speed) {
    $s = new Shop(['policy_speed' => $speed]);
    $a = $s->open(70);
    $tx = $s->pay($a, Q_SATS);
    $s->poll(70);
    $s->confirm($tx, 150);
    $s->chain->failNext('chain', 503, 6);
    $s->cron(86400 + 1000);
    assertEquals('open', $s->row(70)['state'], $speed . ': the chain height is not known after 24 hours: nothing is decided');
    $s->chain->fail = [];
    $s->cron(HOURLY);
    assertEquals('Processing', $s->status(70), $speed . ': with the height the payment has its confirmations: paid');
}

$s = new Shop();
$a = $s->open(71);
$tx = $s->pay($a, Q_SATS);
$s->poll(71);
$s->confirm($tx);
$s->chain->failNext('txs', 404, 6);
$s->cron(86400 + 1000);
assertEquals('open', $s->row(71)['state'], 'The history names a block, but the transaction cannot be read: nothing is decided');
$s->chain->fail = [];
$s->cron(HOURLY);
assertEquals('Processing', $s->status(71), 'It can be read again: paid');

$s = new Shop();
for ($i = 200; $i < 220; $i++) {
    $a = $s->open($i);
    if ($i === 205) {
        $s->pay($a, 40_000_000);
        $s->pay($a, Q_SATS - 40_000_000);
    } else {
        $s->pay($a, Q_SATS);
    }
    $s->poll($i, 2);
    $s->poll($i, 20);
}
foreach (array_keys($s->chain->txs) as $tx) {
    $s->chain->txs[$tx]['height'] = $s->chain->tip + 1;
}
$s->blocks(150);
$s->cron(86400 + 1000);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(20, count(array_filter(range(200, 219), static fn (int $id): bool => $s->status($id) === 'Processing')), 'No cron run for a day, then 21 transactions in one group of 20 orders: all are paid');

// One transaction with two outputs to the address
$s = new Shop();
$a = $s->open(72);
$tx = $s->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]]);
$s->confirm($tx);
$s->stopAfter(fn () => $s->cron(), 'INSERT INTO `' . DB_PREFIX . 'bitcoinsv_output`');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue(count($s->outputs(72)) === 2 && $s->status(72) === 'Processing', 'PHP stops between two outputs of one transaction: the other one is found, and the order is paid');

// The cron retires an address while its page sets a new price
$s = new Shop();
$a = $s->open(73);
$s->cron(86400 + 1200);
$s->cron();
assertEquals('expired', $s->row(73)['state'], 'An address whose 24 hours are over');
$s->setRate(15.0);
$s->chain->onAnswer = static function (string $url) use ($s): void {
    if (str_contains($url, 'coingecko')) {
        $s->chain->onAnswer = null;
        $s->engine->store()->updateInvoiceRow((int) $s->row(73)['id'], ['state' => 'expired']);
    }
};
$view = $s->page(73);
assertTrue($view['address'] === $a && $s->row(73)['state'] === 'open', 'The page gives it a new price at the moment the cron retires it: the address is monitored');
$s->pay($a, (int) $s->row(73)['quote_sats'], true);
$s->cron();
assertEquals('Processing', $s->status(73), 'Its payment is found with the page closed');

// Two partial payments in time, one is dropped around the deadline and returns
$s = new Shop([], ['payment_bitcoinsv_expired_partialpayment_status_id' => 14]);
$a = $s->open(74);
$s->pay($a, 40_000_000, true);
$tx = $s->pay($a, Q_SATS - 40_000_000);
$s->poll(74);
$s->chain->txs[$tx]['dropped'] = true;
$s->poll(74, 700);
$s->poll(74, 150);
$s->cron(200);
assertEquals('short', $s->row(74)['outcome'], 'One of two partial payments is gone when the invoice expires: short');
$s->chain->txs[$tx]['dropped'] = false;
$s->confirm($tx);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->status(74) === 'Processing' && $s->told(74, 'Paid late') === 0, 'It is back, and both were made in time: paid, not late');

// An address that was never ready
$s = new Shop();
$s->order(75);
$s->chain->failNext('chain', 503, 6);
$s->page(75);
$s->setStatus(75, 7);
$s->poll(75, 400);
$s->chain->fail = [];
$s->setStatus(75, 1);
$s->chain->rates = [];
$s->page(75);
assertTrue($s->row(75)['issued_at'] !== null, 'An address that was never ready is read again when the order can be paid again');

// A settled payment that disappears: two data services say so
foreach (['UPDATE `' . DB_PREFIX . 'bitcoinsv_output` SET `present` = 0', 'SET `invalid_at`', 'UPDATE `' . DB_PREFIX . 'order` SET `order_status_id` = \'10\''] as $step => $where) {
    $s = new Shop();
    $s->chain->second = true;
    $a = $s->open(76);
    $tx = $s->pay($a, Q_SATS, true);
    $s->poll(76);
    $s->chain->txs[$tx]['dropped'] = true;
    $s->cron(HOURLY);
    assertTrue($s->stopAfter(fn () => $s->cron(HOURLY), $where), 'A settled payment is gone, and PHP stops at step ' . ($step + 1));
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->status(76) === 'Failed' && $s->told(76, 'Payment invalid: transaction ' . $tx) === 1, 'Step ' . ($step + 1) . ': the order says that the payment is invalid, once');
    $s->chain->txs[$tx]['dropped'] = false;
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->status(76) === 'Processing' && $s->told(76, 'Payment valid again: transaction ' . $tx) === 1, 'Step ' . ($step + 1) . ': it is back, and the order says it, once');
}

// Another payment for the order while a long cron run works
$s = new Shop();
$a = $s->open(77);
$b = $s->open(78);
$s->pay($a, Q_SATS, true);
$s->pay($b, Q_SATS, true);
$s->poll(78);
$tx = $s->pay($b, 9_000_000, true);
$s->db->query('UPDATE `' . DB_PREFIX . "bitcoinsv_invoice` SET `next_check_at` = 0 WHERE `order_id` = 78");
$s->chain->onAnswer = static function (string $url) use ($s): void {
    if (str_contains($url, 'history')) {
        $s->setStatus(78, 11);
    }
};
$s->cron();
$s->chain->onAnswer = null;
assertTrue($s->told(78, $tx) === 1 && $s->told(78, 'arrived while the order is "Refunded"') === 1, 'Refunded during the cron run: the line about more money says so');

// One order fails, the others go on
$s = new Shop();
$a = $s->open(79);
$b = $s->open(80);
$s->pay($a, Q_SATS, true);
$s->pay($b, Q_SATS, true);
$failed = false;
$s->db->onQuery = static function (string $sql) use (&$failed): void {
    if (!$failed && str_starts_with($sql, 'INSERT INTO `' . DB_PREFIX . 'bitcoinsv_output`')) {
        $failed = true;
        throw new Exception('Error: Deadlock found when trying to get lock');
    }
};
$s->cron();
$s->db->onQuery = null;
assertTrue($failed && $s->status(79) === 'Pending' && $s->status(80) === 'Processing' && $s->logged('the check of order #79 stopped') === 1, 'The check of one order fails: the other one is paid, and the log says it');
$s->cron(HOURLY);
assertEquals('Processing', $s->status(79), 'The next cron run pays the first one too');

// The database cannot answer once
$once = static function (Shop $s, string $start): void {
    $done = false;
    $s->db->onQuery = static function (string $sql) use (&$done, $start): void {
        if (!$done && Fiber::getCurrent() === null && str_starts_with($sql, $start)) {
            $done = true;
            throw new Exception('Error: Lock wait timeout exceeded');
        }
    };
};
$s = new Shop();
$a = $s->open(81);
$tx = $s->pay($a, Q_SATS, true);
$once($s, 'SELECT * FROM `' . DB_PREFIX . 'order`');
$s->cron();
$s->db->onQuery = null;
assertTrue($s->row(81)['state'] === 'open' && $s->history(81) === [], 'The order cannot be read: nothing is decided');
$s->cron(HOURLY);
assertTrue($s->status(81) === 'Processing' && count($s->history(81)) === 1 && $s->logged('deleted') === 0, 'The next check pays it, with no false line');

$s = new Shop();
$a = $s->open(83);
$tx = $s->pay($a, 2 * Q_SATS, true);
$s->stopAt(fn () => $s->cron(), 'INSERT INTO `' . DB_PREFIX . 'order_history`');
$once($s, 'INSERT INTO `' . DB_PREFIX . 'order_history`');
$s->cron(HOURLY);
$s->db->onQuery = null;
assertTrue($s->row(83)['state'] === 'open' && $s->history(83) === [], 'PHP stopped before the line of the Settled status, and then the line cannot be written: nothing else happens');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->row(83)['state'] === 'paid' && $s->told(83, $tx) === 1 && $s->told(83, 'Paid over: 71428572 satoshis') === 1 && count($s->history(83)) === 1, 'The next check writes it, with the surplus, once');

$s = new Shop();
$a = $s->open(82);
$s->pay($a, Q_SATS, true);
$s->poll(82);
$tx = $s->pay($a, 9_000_000);
$s->cron(HOURLY);
$s->chain->txs[$tx]['dropped'] = true;
$s->chain->second = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
$s->chain->txs[$tx]['dropped'] = false;
$once($s, 'INSERT INTO `' . DB_PREFIX . 'order_history`');
$s->cron(HOURLY);
$s->db->onQuery = null;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(82, 'transaction ' . $tx . ':0 is on the chain again'), 'More money was dropped and is back, and its line cannot be written once: the next check writes it');

// One transaction with two outputs that is not confirmed yet
$s = new Shop();
$a = $s->open(84);
$tx = $s->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]]);
$s->stopAfter(fn () => $s->cron(), 'INSERT INTO `' . DB_PREFIX . 'bitcoinsv_output`');
assertEquals(2, count($s->outputs(84)), 'Two outputs in one transaction are stored together');
$s->cron(1000);
$s->confirm($tx);
$s->cron();
assertEquals('Processing', $s->status(84), 'PHP stopped after that: the full payment in time pays the order');

// An output that another order has already (one address cannot belong to two orders, but the table must not break)
$s = new Shop();
$a = $s->open(85);
$b = $s->open(86);
$tx = $s->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]]);
$s->confirm($tx);
$s->db->query("INSERT INTO `" . DB_PREFIX . "bitcoinsv_output` (`bsv_invoice_id`, `txid`, `vout`, `sats`, `first_seen_at`, `last_seen_at`, `present`, `created_at`, `updated_at`) VALUES (" . (int) $s->row(86)['id'] . ", '{$tx}', 0, 1, 1, 1, 1, '2027-01-01', '2027-01-01')");
$s->cron();
assertTrue(count($s->outputs(85)) === 1 && $s->logged('already recorded for another order') === 1, 'One of two outputs is recorded already: the other one is stored');

// The checks before the last step fail for one order
$s = new Shop();
$a = $s->open(87);
$b = $s->open(88);
$first = $s->pay($a, 10_000_000);
$s->poll(87);
$s->pay($b, Q_SATS, true);
$s->chain->txs[$first]['dropped'] = true;
$s->db->onQuery = static function (string $sql) use ($s): void {
    if (str_starts_with($sql, 'UPDATE `' . DB_PREFIX . 'bitcoinsv_output`') && str_contains($sql, "`id` = 1")) {
        throw new Exception('Error: Deadlock found when trying to get lock');
    }
};
$s->cron();
$s->db->onQuery = null;
assertTrue($s->status(88) === 'Processing' && $s->logged('the check of order #87 stopped') === 1 && (int) $s->row(87)['next_check_at'] > $s->clock->time, 'The check of one order fails early: the orders behind it are paid, and it is tried again later');

// A late payment that is dropped
$s = new Shop();
$a = $s->open(89);
$s->poll(89, 1000);
$tx = $s->pay($a, Q_SATS);
$s->poll(89);
assertEquals('closed_late', $s->poll(89)['msg'], 'A late payment: the page says it');
$s->chain->txs[$tx]['dropped'] = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
$view = $s->page(89);
assertTrue($view['msg'] === 'invoice_expired' && $view['dropped'] === true && $view['txid'] === null, 'It is dropped: the page no longer says that the invoice was paid');
assertTrue($s->engine->needsNewOrder(89), 'The customer can place the order again');
$s->chain->txs[$tx]['dropped'] = false;
$s->cron(HOURLY);
assertTrue($s->page(89)['msg'] === 'closed_late' && !$s->engine->needsNewOrder(89), 'It is back: paid late again');

// PHP stops before the Settled line, and another payment has a line already
$s = new Shop();
$a = $s->open(90);
$old = $s->pay($a, 5_000_000);
$s->setStatus(90, 7);
$s->cron();
$s->setStatus(90, 1);
$tx = $s->pay($a, Q_SATS, true);
$s->clock->time += 61;
$s->page(90);
assertEquals('Processing', $s->status(90), 'An older payment was noted, then the order is paid');
$s = new Shop();
$a = $s->open(91);
$old = $s->pay($a, 5_000_000);
$s->setStatus(91, 7);
$s->cron();
$s->setStatus(91, 1);
$tx = $s->pay($a, Q_SATS, true);
$s->clock->time += 61;
$s->stopAt(fn () => $s->page(91), 'INSERT INTO `' . DB_PREFIX . 'order_history`');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->row(91)['state'] === 'paid' && $s->told(91, 'Received') === 1 && $s->told(91, $tx) === 1, 'PHP stops before its line: the next check writes the payment that paid the order');

// The clean-up of old addresses fails for one order, again and again
$s = new Shop();
$s->open(94);
$s->cron(86400 + 1200);
$s->db->onQuery = static function (string $sql): void {
    if (str_starts_with($sql, 'UPDATE `' . DB_PREFIX . 'bitcoinsv_invoice`') && str_contains($sql, "`state` = 'expired'")) {
        throw new Exception('Error: Deadlock found when trying to get lock');
    }
};
$s->pay($s->open(96), Q_SATS, true);
$s->cron();
$s->db->onQuery = null;
assertTrue($s->status(96) === 'Processing' && $s->logged('the check of order #94 stopped') === 1, 'The clean-up of one address fails: the other orders are still checked');

// Two equal outputs in one transaction after the order was paid
$s = new Shop();
$a = $s->open(92);
$s->pay($a, Q_SATS, true);
$s->poll(92);
$tx = $s->chain->addTx([[$a, 7_000_000], [$a, 7_000_000]]);
$s->confirm($tx);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(92, $tx . ':0') === 1 && $s->told(92, $tx . ':1') === 1, 'More money in two equal outputs: both are named');

// The same on an order that ended late or short
foreach (['late' => Q_SATS, 'short' => 20_000_000] as $kind => $sats) {
    $s = new Shop();
    $a = $s->open(93);
    if ($kind === 'short') {
        $s->pay($a, $sats, true);
        $s->poll(93);
    }
    $s->cron(1000);
    if ($kind === 'late') {
        $s->pay($a, $sats, true);
        $s->cron(HOURLY);
    }
    assertEquals($kind, $s->row(93)['outcome'], "An order that ended {$kind}");
    $tx = $s->chain->addTx([[$a, 5_000_000], [$a, 6_000_000]]);
    $s->confirm($tx);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->told(93, '0.05000000 BSV to ' . $a) === 1 && $s->told(93, '0.06000000 BSV to ' . $a) === 1, 'More money in two outputs of one transaction: both are named, once');
}

// ---- A block is replaced: a payment leaves the chain, waits again or moves to another block --------------------
$s = new Shop(['policy_speed' => 'SPEED_LOW']);
$a = $s->open(97);
$tx = $s->pay($a, Q_SATS, true);
$s->poll(97);
$s->chain->txs[$tx]['dropped'] = true;
$s->blocks(6);
$view = $s->poll(97);
assertTrue($s->status(97) === 'Pending' && $view['state'] === 'seen' && $view['msg'] === 'seen', '6 confirmations asked, one seen, then the payment leaves the chain and 6 blocks come: not paid');
$s->poll(97, 130);
assertTrue($s->status(97) !== 'Processing' && $s->told(97, 'reverted or dropped') === 1, 'The next check says that it was dropped');

$s = new Shop();
$a = $s->open(98);
$tx = $s->pay($a, 40_000_000, true);
$s->poll(98);
$s->chain->txs[$tx]['dropped'] = true;
$rest = $s->pay($a, Q_SATS - 40_000_000, true);
$s->poll(98);
assertTrue($s->status(98) === 'Pending', 'The first part leaves the chain when the rest arrives: not paid');
$s->poll(98, 130);
$s->cron(1000);
assertTrue($s->status(98) !== 'Processing' && $s->row(98)['outcome'] === 'short' && $s->told(98, $tx) === 1 && $s->told(98, $rest) === 1, 'It ends as a partial payment');

$s = new Shop(['policy_speed' => 'SPEED_LOWMEDIUM']);
$a = $s->open(99);
$tx = $s->pay($a, Q_SATS, true);
$s->poll(99);
$s->chain->txs[$tx]['height'] = null;
$s->blocks(3);
$s->chain->failNext('txs', 503, 3);
$s->poll(99);
assertTrue($s->status(99) === 'Pending', 'The payment waits for a block again, and it cannot be read: its old block does not count');
$s->chain->fail = [];
$s->confirm($tx, 2);
$s->poll(99, 400);
assertTrue($s->status(99) === 'Processing' && $s->told(99, 'block ' . $s->chain->txs[$tx]['height']) === 1, 'It gets its confirmations in the new block: paid');

foreach ([0, 6, 9] as $blocks) {
    $s = new Shop();
    $s->chain->second = true;
    $a = $s->open(100);
    $tx = $s->pay($a, Q_SATS, true);
    $s->poll(100);
    $s->chain->txs[$tx]['dropped'] = true;
    $s->blocks($blocks);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->status(100) === 'Failed' && $s->told(100, 'Payment invalid: transaction ' . $tx) === 1, "The payment of a paid order leaves the chain while {$blocks} blocks come: the order says it, once");
}

$s = new Shop();
$s->chain->second = true;
$a = $s->open(101);
$tx = $s->pay($a, Q_SATS, true);
$s->poll(101);
$s->chain->txs[$tx]['unlisted'] = true;
$s->cron(HOURLY);
$s->blocks(6);
for ($i = 0; $i < 4; $i++) {
    $s->cron(HOURLY);
}
assertTrue($s->status(101) === 'Processing' && $s->told(101, 'Payment invalid') === 0 && $s->outputs(101)[0]['conf6_at'] !== null, 'Only one data service does not list the payment: the order stays paid, and the watch of the payment ends');

$s = new Shop();
$a = $s->open(102);
$tx = $s->pay($a, Q_SATS);
$s->poll(102);
$s->cron(86400 + 800);
$s->chain->txs[$tx]['dropped'] = true;
$s->cron(400);
assertTrue($s->row(102)['state'] === 'open' && $s->told(102, 'Invoice payment is invalid') === 0, 'A payment without a confirmation is missing from one answer when the 24 hours end: nothing is decided yet');
$s->cron(400);
assertTrue($s->told(102, 'reverted or dropped') === 1 && $s->told(102, 'Invoice payment is invalid') === 0, 'It is missing again: dropped');

// Payments that are back
$s = new Shop();
$s->chain->second = true;
$a = $s->open(103);
$first = $s->pay($a, Q_SATS);
$s->poll(103);
$s->chain->txs[$first]['dropped'] = true;
$s->poll(103);
$s->poll(103, 130);
$tx = $s->pay($a, Q_SATS, true);
$s->poll(103);
assertEquals('Processing', $s->status(103), 'One payment was dropped and another one paid the order');
$s->chain->txs[$tx]['dropped'] = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals('Failed', $s->status(103), 'That one is gone too');
$s->chain->txs[$tx]['dropped'] = false;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->status(103) === 'Processing' && $s->told(103, 'Payment valid again: transaction ' . $tx) === 1, 'It is back while the first one stays gone: the order says it, once');

$s = new Shop();
$s->chain->second = true;
$a = $s->open(104);
$one = $s->pay($a, 40_000_000, true);
$two = $s->pay($a, Q_SATS - 40_000_000, true);
$s->poll(104);
$s->chain->txs[$one]['dropped'] = $s->chain->txs[$two]['dropped'] = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->status(104) === 'Failed' && $s->told(104, 'Payment invalid: transaction ' . $one) === 1 && $s->told(104, 'Payment invalid: transaction ' . $two) === 1, 'An order paid in two parts, and both are gone: each is named');
$s->chain->txs[$one]['dropped'] = false;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->status(104) === 'Failed' && $s->told(104, 'Payment valid again: transaction ' . $one) === 1, 'One part is back: the order says it and stays invalid');
$s->chain->txs[$two]['dropped'] = false;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->status(104) === 'Processing' && $s->told(104, 'Payment valid again: transaction ' . $two) === 1, 'Both are back: the order is paid again');

// The order history cannot be written until the monitoring is over
$s = new Shop();
$s->chain->second = true;
$a = $s->open(105);
$s->pay($a, Q_SATS, true);
$s->poll(105);
$s->blocks(6);
$tx = $s->pay($a, 9_000_000);
$s->cron(HOURLY);
$s->chain->txs[$tx]['dropped'] = true;
$s->db->onQuery = static function (string $sql): void {
    if (str_starts_with($sql, 'INSERT INTO `' . DB_PREFIX . 'order_history`')) {
        throw new Exception('Error: Deadlock found when trying to get lock');
    }
};
for ($i = 0; $i < 30; $i++) {
    $s->cron(HOURLY);
}
$s->db->onQuery = null;
for ($i = 0; $i < 4; $i++) {
    $s->cron(HOURLY);
}
assertEquals(1, $s->told(105, 'reverted or dropped'), 'The order history cannot be written for longer than the monitoring: the line about a dropped payment comes afterwards');

// The page after the price ran out, while no data service answers
$s = new Shop();
$a = $s->open(106);
$s->cron(950);
$s->pay($a, Q_SATS);
$s->clock->time += 300;
$s->chain->failNext('history', 503, 9);
$before = $s->row(106)['quote_at'];
$view = $s->page(106);
assertTrue($s->row(106)['quote_at'] === $before && $view['address'] === null, 'A late payment, and no data service answers when the page is opened: no new price');
$s->chain->fail = [];
$s->poll(106, 400);
assertEquals('late', $s->row(106)['outcome'], 'The next check finds the payment: paid late');

// ---- The order got its status, and then something fails --------------------------------------------------------
foreach (['short' => 40_000_000, 'late' => Q_SATS, 'unconfirmed' => Q_SATS] as $kind => $sats) {
    foreach (['another extension fails' => null, 'PHP stops before the record' => "order` SET `order_status_id` = '1", 'PHP stops after the record' => 'INSERT INTO `' . DB_PREFIX . 'order_history`'] as $trouble => $where) {
        $s = new Shop([], $kind === 'late' ? ['payment_bitcoinsv_expired_paidlate_status_id' => 10] : []);
        $a = $s->open(107);
        if ($kind === 'late') {
            $s->cron(950);
        }
        $tx = $s->pay($a, $sats);
        if ($kind !== 'late') {
            $s->poll(107);
        }
        $s->clock->time += $kind === 'unconfirmed' ? 86400 + 900 : 900;
        if ($where === null) {
            $s->orders->onChanged = static function () use ($s): void {
                $s->orders->onChanged = null;
                throw new Exception('Another extension failed');
            };
            $s->cron();
        } else {
            $s->stopAfter(fn () => $s->cron(), $where);
        }
        $s->confirm($tx);
        $s->cron(400);
        $s->cron(HOURLY);
        $view = $s->page(107);
        assertTrue($s->status(107) === 'Failed' && $s->row(107)['outcome'] === $kind && $view['msg'] === 'closed_' . $kind && count($s->history(107)) === ($kind === 'late' ? 2 : 1) && $s->told(107, $tx) === 1, "An order ends as {$kind}, and {$trouble}: one record, and the page says it");
    }
}

// ---- The merchant changes the order while a check works on it --------------------------------------------------
foreach (['Complete' => 5, 'Canceled' => 7] as $name => $status) {
    $s = new Shop();
    $first = $s->open(108);
    $a = $s->open(109);
    $s->pay($first, Q_SATS);
    $tx = $s->pay($a, 40_000_000);
    $s->poll(109, 5);
    $s->poll(108, 5);
    $s->confirm(array_key_first($s->chain->txs));
    $s->clock->time += 900;
    $s->orders->onMail = static function (int $id) use ($s, $status): void {
        if ($id === 108) {
            $s->setStatus(109, $status);
        }
    };
    $s->cron();
    $s->orders->onMail = null;
    $s->cron(HOURLY);
    assertTrue($s->status(108) === 'Processing' && $s->status(109) === $name && $s->told(109, $tx) === 1 && $s->told(109, 'Invoice expired') === 0, "The merchant sets an order with a partial payment to {$name} during the cron run: it stays {$name}, and the payment has its line");
}
$s = new Shop();
$a = $s->open(110);
$s->cron(950);
$tx = $s->pay($a, Q_SATS);
$s->chain->onAnswer = static function (string $url) use ($s): void {
    if (str_ends_with($url, '/txs')) {
        $s->setStatus(110, 5);
    }
};
$s->poll(110, 400);
$s->chain->onAnswer = null;
$s->cron(HOURLY);
assertTrue($s->status(110) === 'Complete' && $s->told(110, $tx) === 1, 'The merchant accepts a late payment while the page checks the order: it stays Complete');

// ---- The line of the unconfirmed payment is not the record of the settlement ------------------------------------
$s = new Shop([], ['payment_bitcoinsv_paid_status_id' => 15]);
$a = $s->open(111);
$tx = $s->pay($a, 2 * Q_SATS);
$s->poll(111);
assertEquals('Paid', $s->status(111), 'A shop with its own status for unconfirmed payments');
$s->confirm($tx);
$s->stopAfter(fn () => $s->cron(), "order` SET `order_status_id` = '2'");
$s->cron();
$s->cron();
assertTrue($s->status(111) === 'Processing' && $s->told(111, 'Paid over') === 1 && $s->told(111, 'block ') === 1, 'PHP stops between the Settled status and its record: the record with the block and the surplus comes afterwards');

// ---- Totals with 3 decimals --------------------------------------------------------------------------------------
foreach ([12.395, 10.125, 1.295, 12.394] as $total) {
    $s = new Shop();
    $a = $s->open(112, $total, 'KWD');
    $view = $s->poll(112);
    assertTrue($a !== '' && $view['address'] === $a && $view['fiat_total'] === number_format($total, 3, '.', ''), 'A total of ' . $total . ' KWD has an address and can be paid');
    $s->pay($a, (int) ceil($total / 4.3 * 1e8 - 1e-6), true);
    $s->poll(112);
    assertEquals('Processing', $s->status(112), 'A total of ' . $total . ' KWD is paid');
}

// ---- The customer goes back and confirms the order with another payment method ----------------------------------
$s = new Shop();
$s->order(113);
$s->setStatus(113, 1);
$s->page(113);
$s->setStatus(113, 1);
$s->cron(1000);
assertEquals('Pending', $s->status(113), 'The customer went back and confirmed the order with another payment method: the order does not expire');
$s = new Shop();
$s->order(114);
$s->setStatus(114, 1);
$s->page(114);
$s->cron(1000);
assertEquals('Expired', $s->status(114), 'Nobody paid: the order expires');
$s->page(114);
assertEquals('Pending', $s->status(114), 'The customer opens the page again: a new price');
$s->cron(1000);
assertEquals('Expired', $s->status(114), 'Nobody paid the new price: the order expires again');

// ---- Version 1.0.0 named only the first of several partial payments ---------------------------------------------
$s = new Shop();
$a = $s->open(115);
$one = $s->pay($a, 20_000_000, true);
$two = $s->pay($a, 20_000_000, true);
$s->poll(115);
$s->cron(1000);
$both = array_column($s->outputs(115), 'txid');
$s->db->query('UPDATE `' . DB_PREFIX . 'order_history` SET `comment` = REPLACE(`comment`, \', ' . $both[1] . '\', \'\') WHERE `order_id` = \'115\'');
$s->db->query('UPDATE `' . DB_PREFIX . 'bitcoinsv_output` SET `noted` = 0');
assertTrue($s->told(115, $both[0]) === 1 && $s->told(115, $both[1]) === 0, 'The record as version 1.0.0 wrote it');
$s->setStatus(115, 5);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(2, count($s->history(115)), 'Two partial payments that version 1.0.0 recorded with their total: no second line');
$more = $s->pay($a, 20_000_000, true);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(115, $more) === 1 && count($s->history(115)) === 3, 'A payment after that gets its line');

// ---- The line about another payment was written, PHP stops, and the payment gets its block --------------------
foreach (['after the order was paid' => 2, 'after the order was canceled' => 7, 'after the order was marked paid by hand' => 5] as $when => $status) {
    $s = new Shop();
    $a = $s->open(116);
    if ($status === 2) {
        $s->pay($a, Q_SATS, true);
        $s->poll(116);
    } else {
        $s->setStatus(116, $status);
        $s->cron();
    }
    $tx = $s->pay($a, 9_000_000);
    $s->clock->time += HOURLY;
    assertTrue($s->stopAfter(fn () => $s->cron(), 'INSERT INTO `' . DB_PREFIX . 'order_history`'), 'PHP stops after the line about another payment');
    $s->confirm($tx);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertTrue($s->told(116, $tx) === 1 && (int) array_values(array_filter($s->outputs(116), fn (array $o): bool => $o['txid'] === $tx))[0]['noted'] === 1, "A payment {$when}, and PHP stops after its line: one line, although it is in a block now");
}

// ---- Orders that version 1.0.0 left behind ------------------------------------------------------------------------
$invoice = 'UPDATE `' . DB_PREFIX . 'bitcoinsv_invoice` SET ';
foreach (['canceled' => 7, 'marked paid by hand' => 5] as $how => $status) {
    $s = new Shop();
    $a = $s->open(117);
    $s->pay($a, 20_000_000, true);
    $s->poll(117);
    $s->setStatus(117, $status);
    $s->cron();
    $s->db->query($invoice . '`watch_until` = NULL');
    $s->cron();
    $tx = $s->pay($a, Q_SATS - 20_000_000, true);
    $s->cron(HOURLY);
    $s->cron(HOURLY);
    assertEquals(1, $s->told(117, $tx), "An order with a payment was {$how} on version 1.0.0, which did not watch it: a payment after the update has its line");
}
$s = new Shop();
$a = $s->open(118);
$s->pay($a, Q_SATS, true);
$s->setStatus(118, 7);
$s->cron();
$s->db->query($invoice . '`watch_until` = NULL');
$s->cron(HOURLY);
$s->setStatus(118, 1);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(118), 'A paid order was canceled on version 1.0.0, and the merchant sets it back after the update: it is paid');

$s = new Shop();
$a = $s->open(119);
$tx = $s->pay($a, Q_SATS, true);
$s->clock->time += 86400 + 1200;
$s->db->query($invoice . "`state` = 'expired'");
$s->cron();
$s->cron();
assertTrue($s->status(119) === 'Processing' && $s->told(119, $tx) === 1, 'Version 1.0.0 closed an order without a last check: the first check after the update finds its payment');
$s = new Shop();
$s->open(119);
$s->clock->time += 86400 + 1200;
$s->db->query($invoice . "`state` = 'expired'");
$s->cron();
$s->cron();
$s->cron();
$calls = $s->chain->count('/history/all');
for ($i = 0; $i < 5; $i++) {
    $s->cron(HOURLY);
}
assertTrue($calls > 0 && $s->chain->count('/history/all') === $calls && $s->status(119) === 'Pending' && $s->history(119) === [], 'Nothing was paid: the address is read once more, and the order stays as it was');
$view = $s->page(119);
assertTrue($view['state'] === 'waiting' && $view['quote_bsv'] !== '', 'and the customer still gets a new price on the payment page');

$s = new Shop();
$s->chain->second = true;
$a = $s->open(120);
$tx = $s->pay($a, Q_SATS, true);
$s->poll(120);
$s->db->query('UPDATE `' . DB_PREFIX . 'bitcoinsv_output` SET `counted` = 0, `noted` = 0');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(120, $tx) === 1 && $s->told(120, 'Another Bitcoin SV') === 0, 'PHP stopped in version 1.0.0 before it marked the payment of a paid order: it is not called another payment');
$s->chain->txs[$tx]['dropped'] = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(120, 'Payment invalid: transaction ' . $tx), 'and it is the payment of the order: the order says it when it leaves the chain');

// ---- What the lines of the order history say -----------------------------------------------------------------------
$s = new Shop();
$s->order(121);
$s->setStatus(121, 1);
$s->page(121);
$s->orders->addHistory(121, 1, 'The customer called: delivery on Friday, please.', false);
$s->cron(1000);
assertTrue($s->status(121) === 'Expired' && $s->told(121, 'Invoice expired without payment.') === 1, 'A comment of the merchant does not keep an unpaid order from expiring');
$s = new Shop();
$s->config->values['payment_bank_transfer_bank_1'] = "Example Bank\nIBAN XX00 0000";
$s->order(121);
$s->setStatus(121, 1);
$s->page(121);
$s->orders->addHistory(121, 1, "Bank Transfer Instructions\n\nExample Bank\nIBAN XX00 0000\n\nYour order will not ship until we receive payment.", true);
$s->cron(1000);
assertEquals('Pending', $s->status(121), 'The customer went back and confirmed the order with a bank transfer: it does not expire');

foreach (['cash on delivery' => '', 'a bank transfer' => "Example Bank\nIBAN XX00 0000"] as $method => $line) {
    $s = new Shop();
    $s->config->values['payment_bank_transfer_bank_1'] = "Example Bank\nIBAN XX00 0000";
    $s->order(121);
    $s->setStatus(121, 1);
    $s->page(121);
    $s->cron(1000);
    $s->orders->addHistory(121, 1, $line, $line !== '');
    $s->cron(1000);
    $s->cron(1000);
    assertEquals('Pending', $s->status(121), "The order expired, and the customer confirmed it with {$method} after that: it does not expire again");
}

$s = new Shop();
$s->chain->second = true;
$a = $s->open(122);
$first = $s->pay($a, Q_SATS);
$s->poll(122);
$s->chain->txs[$first]['dropped'] = true;
$second = $s->pay($a, Q_SATS, true);
$s->cron();
assertTrue($s->status(122) === 'Processing' && $s->told(122, 'Received 0.71428572 BSV of 0.71428572 BSV') === 1 && $s->told(122, 'Another Bitcoin SV') === 0, 'A payment was replaced by another one: the record names only the payment that arrived, and nothing has to be sent back');
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(122, 'reverted or dropped') === 1 && $s->told(122, 'Another Bitcoin SV') === 0, 'and the order says that the first one was dropped');
$s->chain->txs[$first]['dropped'] = false;
$s->confirm($first);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(122, $first . ':0 is on the chain again') + $s->told(122, 'Another Bitcoin SV'), 'It arrives after all: the order says that once');

$s = new Shop();
$a = $s->open(123);
$s->pay($a, Q_SATS);
$s->poll(123);
$s->setTotal(123, 12.0);
$s->cron(1000);
$s->cron();
assertEquals(1, $s->told(123, 'underpayment: received 0.71428572 BSV of 0.85714287 BSV expected'), 'The total went up after the payment: the underpayment line has the amount for the new total');
$s = new Shop();
$a = $s->open(123);
$s->pay($a, 40_000_000, true);
$s->setTotal(123, 5.0);
$s->cron();
assertTrue($s->status(123) !== 'Pending' && $s->told(123, 'Received 0.40000000 BSV of 0.35714286 BSV') === 1, 'The total went down: so has the record of the payment');

$s = new Shop();
$a = $s->open(124);
$tx = $s->pay($a, Q_SATS);
$s->chain->txs[$tx]['unread'] = true;
$s->cron(1000);
$s->cron();
assertTrue($s->status(124) === 'Pending' && $s->told(124, 'expired without payment') === 0, 'The address has a transaction that could not be read: the order is not called expired without payment');
$s->chain->txs[$tx]['unread'] = false;
$s->confirm($tx);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(124), 'It can be read again: the order is paid');

$s = new Shop([], ['payment_bitcoinsv_paid_status_id' => 15]);
$s->chain->second = true;
$a = $s->open(125);
$tx = $s->pay($a, Q_SATS);
$s->poll(125);
$before = $s->status(125);
$s->chain->txs[$tx]['dropped'] = true;
for ($i = 0; $i < 4; $i++) {
    $s->cron(1000);
}
assertTrue($before === 'Paid' && $s->status(125) === 'Expired' && $s->told(125, 'Invoice expired without payment.') === 1 && $s->told(125, 'for a new price') === 0, 'The payment was dropped and the invoice expired: the order expires like any other unpaid order');
$s->chain->txs[$tx]['dropped'] = false;
$s->confirm($tx);
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals('Processing', $s->status(125), 'The payment arrives after all, sent in time: the order is paid');

$s = new Shop();
$s->chain->second = true;
$a = $s->open(126);
$tx = $s->pay($a, Q_SATS);
$s->poll(126);
$s->setStatus(126, 2);
$s->cron();
$s->chain->txs[$tx]['dropped'] = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertTrue($s->told(126, 'reverted or dropped') === 1 && $s->told(126, 'Order remains unpaid') === 0 && $s->told(126, 'Do not deliver until it is back on the chain') === 1, 'A dropped payment of an order that was marked paid by hand: the line does not call the order unpaid');

// ---- A block that an earlier check stored does not settle an order: the check of now must find the payment in it ---
foreach (['no new check' => 127, 'no address history' => 128, 'moved to the newest block' => 129] as $case => $id) {
    $s = new Shop(['policy_speed' => 'SPEED_LOW']);
    $s->chain->second = true;
    $a = $s->open($id);
    $tx = $s->pay($a, Q_SATS, true);
    $s->cron();
    if ($id === 129) {
        $s->blocks(5);
        $s->confirm($tx);
        $s->chain->txs[$tx]['unread'] = true;
        $s->cron();
        $text = 'A payment moved to a new block, and its details are missing in the answer: it does not have 6 confirmations';
    } else {
        $s->chain->txs[$tx]['dropped'] = true;
        $s->blocks(6);
        if ($id === 128) {
            $s->chain->failNext('history', 503, 4);
        }
        $s->clock->time += $id === 128 ? 61 : 2;
        $s->page($id);
        $text = 'A payment with 1 of 6 confirmations left the chain, ' . $case . ', and 6 blocks came: the order is not settled';
    }
    assertTrue($s->status($id) === 'Pending' && $s->told($id, 'settled') === 0, $text);
    $s->chain->txs[$tx]['dropped'] = false;
    $s->chain->txs[$tx]['unread'] = false;
    $s->confirm($tx, 6);
    $s->cron();
    $s->cron();
    assertEquals('Processing', $s->status($id), 'It has 6 confirmations, as a check of now shows: the order is settled');
}
$s = new Shop();
$s->chain->second = true;
$a = $s->open(130);
$tx = $s->pay($a, Q_SATS, true);
$s->cron();
$s->blocks(5);
$s->confirm($tx);
$s->chain->txs[$tx]['unread'] = true;
$s->cron(HOURLY);
$s->chain->txs[$tx]['unread'] = false;
$s->chain->txs[$tx]['dropped'] = true;
$s->cron(HOURLY);
$s->cron(HOURLY);
assertEquals(1, $s->told(130, 'Payment invalid: transaction ' . $tx), 'The payment of a settled order moved to a new block and then left the chain: the order says it');

// ---- PHP stops between the line about a dropped payment and its mark, and the payment comes back -------------------
foreach (['canceled order' => 131, 'second payment of a paid order' => 132] as $case => $id) {
    $s = new Shop();
    $s->chain->second = true;
    $a = $s->open($id);
    if ($id === 132) {
        $s->pay($a, Q_SATS, true);
        $s->cron();
    } else {
        $s->setStatus($id, 7);
    }
    $tx = $s->pay($a, 9_000_000);
    $s->cron(HOURLY);
    $s->chain->txs[$tx]['dropped'] = true;
    $s->cron(HOURLY);
    assertTrue($s->stopAfter(fn () => $s->cron(HOURLY), 'INSERT INTO `' . DB_PREFIX . 'order_history`') && $s->told($id, 'reverted or dropped') === 1 && (int) array_column($s->outputs($id), 'present', 'txid')[$tx] === 1, 'Dropped payment, ' . $case . ': PHP stops after the line and before the mark');
    $s->chain->txs[$tx]['dropped'] = false;
    foreach ([1, 2, 3] as $_) {
        $s->cron(HOURLY);
    }
    assertEquals(1, $s->told($id, $tx . ':0 is on the chain again'), 'Dropped payment, ' . $case . ': it came back, and the order says it once');
    $s->chain->txs[$tx]['dropped'] = true;
    $s->cron(HOURLY);
    $s->chain->txs[$tx]['dropped'] = false;
    $s->cron(HOURLY);
    assertEquals(1, $s->told($id, 'is on the chain again'), 'Dropped payment, ' . $case . ': missing from one answer only, no new line');
}

// The script of the page
$page = (string) file_get_contents(__DIR__ . '/../catalog/view/template/payment/bitcoinsv_pay.twig');
assertTrue(preg_match('/function stop\(label\) \{[^}]*show\(el\(\'bsv-pay-details\'\), false\)/', $page) === 1, 'A page that no longer checks takes the address and the old price away');
