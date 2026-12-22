<?php

declare(strict_types=1);

/**
 * OpenCart orders: which orders can be paid, and the order status each payment event sets.
 * Defaults: new and paid = Pending (1), settled = Processing (2), invalid and expired (partial payment) = Failed (10),
 * expired and expired (paid late) = Expired (14). OpenCart counts Pending as a processing status.
 */

use BsvData\Gateway\OpenCart\OpenCartPlatform;

// The payment method code, as OpenCart stores it
assertEquals('bitcoinsv.bitcoinsv', OpenCartPlatform::methodCode(['name' => 'Bitcoin SV (BSV)', 'code' => 'bitcoinsv.bitcoinsv']), 'Method code from an array');
assertEquals('bitcoinsv.bitcoinsv', OpenCartPlatform::methodCode('{"name":"Bitcoin SV (BSV)","code":"bitcoinsv.bitcoinsv"}'), 'Method code from JSON');
assertEquals('cod.cod', OpenCartPlatform::methodCode('cod.cod'), 'Method code from a plain text');
assertEquals('', OpenCartPlatform::methodCode(null), 'No method code');

// Paid statuses
[$p] = shop(1);
assertEquals([1, 14], $p->waitingStatuses(), 'Waiting statuses: new/paid and expired');
assertTrue(!$p->isPaidStatus(1), 'Pending is not paid, though OpenCart lists it as processing');
assertTrue($p->isPaidStatus(2) && $p->isPaidStatus(3) && $p->isPaidStatus(5), 'Processing, Shipped and Complete are paid');
assertTrue(!$p->isPaidStatus(7) && !$p->isPaidStatus(10) && !$p->isPaidStatus(14) && !$p->isPaidStatus(0), 'Canceled, Failed, Expired and no status are not paid');

// Order state
$state = static fn (int $status, string $method = 'bitcoinsv.bitcoinsv'): ?string => shop($status, $method)[0]->order(7)['state'] ?? null;
assertEquals('payable', $state(1), 'Pending order: payable');
assertEquals('payable', $state(14), 'Expired order: payable (a new price can be set)');
assertEquals('paid', $state(2), 'Processing order: paid');
assertEquals('paid', $state(5), 'Complete order: paid');
assertEquals('closed', $state(7), 'Canceled order: closed');
assertEquals('closed', $state(10), 'Failed order: closed');
assertEquals('closed', $state(0), 'Order not confirmed yet: closed');
assertEquals('closed', $state(1, 'cod.cod'), 'Pending order of another payment method: closed');
assertEquals(null, shop(1)[0]->order(8), 'Unknown order: null');
$o = shop(1)[0]->order(7);
assertTrue($o['total'] === 10.0 && $o['currency'] === 'USD', 'Total and currency code');

// Events
$run = static function (int $status, string $event, array $config = []): array {
    [$p, $model, $cfg] = shop($status);
    $cfg->values = array_merge($cfg->values, $config);
    $ok = $p->event(7, $event, 'Details.');

    return [$ok, $model->history, $model->order['order_status_id']];
};

[$ok, $h, $s] = $run(1, 'settled');
assertTrue($ok && $s === 2 && count($h) === 1, 'settled: Pending to Processing');
assertEquals("Payment status update: Fully paid and settled.\nDetails.", $h[0]['comment'], 'settled: comment');
assertTrue($h[0]['notify'], 'settled: customer notified');

[$ok, $h, $s] = $run(1, 'settled_over');
assertTrue($ok && $s === 2 && $h[0]['notify'] && str_contains($h[0]['comment'], 'Overpaid and settled'), 'settled_over: Processing, notified');

[$ok, $h] = $run(1, 'seen');
assertTrue($ok && $h === [], 'seen: Paid status equals Pending: nothing added');
[$ok, $h, $s] = $run(1, 'seen', ['payment_bitcoinsv_paid_status_id' => 15]);
assertTrue($ok && $s === 15 && !$h[0]['notify'] && str_starts_with($h[0]['comment'], 'Payment status update: Full payment received; waiting for settlement.'), 'seen: moves to the Paid status when it differs, not notified');
[$ok, $h, $s] = $run(14, 'seen');
assertTrue($ok && $s === 1, 'seen: from Expired back to the Paid status');
[$ok, $h, $s] = $run(7, 'seen');
assertTrue($ok && $s === 7 && $h === [], 'seen: a canceled order is not moved');

[$ok, $h, $s] = $run(1, 'expired');
assertTrue($ok && $s === 14 && !$h[0]['notify'] && str_contains($h[0]['comment'], 'Invoice expired without payment'), 'expired: Pending to Expired, not notified');
[$ok, $h, $s] = $run(2, 'expired');
assertTrue($ok && $s === 2 && $h === [], 'expired: a processing order is not moved');

[$ok, $h, $s] = $run(14, 'requoted');
assertTrue($ok && $s === 1 && $h[0]['comment'] === 'Details.' && !$h[0]['notify'], 'requoted: Expired back to Pending, no status text');
[$ok, $h, $s] = $run(1, 'requoted');
assertTrue($ok && $s === 1 && $h === [], 'requoted: a pending order is not changed');

[$ok, $h, $s] = $run(1, 'short');
assertTrue($ok && $s === 10 && str_contains($h[0]['comment'], 'partial payment'), 'short: Expired (partial payment) status');
[$ok, $h, $s] = $run(14, 'late');
assertTrue($ok && $s === 14 && count($h) === 1 && str_contains($h[0]['comment'], 'fully paid after expiration'), 'late: same status, the comment is still added');
[$ok, $h, $s] = $run(1, 'late');
assertTrue($ok && $s === 14 && $h[0]['notify'] && str_contains($h[0]['comment'], 'Manual review is recommended.'), 'late: Pending to Expired (paid late), customer notified');
[$ok, $h, $s] = $run(2, 'invalid');
assertTrue($ok && $s === 10 && str_contains($h[0]['comment'], 'Invoice payment is invalid'), 'invalid: Processing to Failed');

[$ok, $h, $s] = $run(10, 'valid_again');
assertTrue($ok && $s === 2 && !$h[0]['notify'] && str_starts_with($h[0]['comment'], 'Payment status update: Fully paid and settled.'), 'valid_again: Failed back to Processing, not notified');
[$ok, $h, $s] = $run(7, 'valid_again');
assertTrue($ok && $s === 7 && $h[0]['comment'] === 'Details.', 'valid_again: a canceled order keeps its status, a comment is added');

// Notes are added once and the customer does not see them
[$p, $model] = shop(2);
$p->event(7, 'note', 'Another payment arrived.');
$p->event(7, 'note', 'Another payment arrived.');
assertTrue(count($model->history) === 1 && !$model->history[0]['notify'] && $model->order['order_status_id'] === 2, 'note: added once, not notified, status kept');
[$p] = shop(0);
assertTrue(!$p->event(7, 'note', 'x'), 'note: an order with no status takes no comment');
assertTrue(!shop(1)[0]->event(8, 'settled', 'x'), 'Unknown order: event fails');
